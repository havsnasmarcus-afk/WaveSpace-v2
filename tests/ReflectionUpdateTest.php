<?php
declare(strict_types=1);

require_once __DIR__ . '/SessionTestCase.php';

/** US10 – "Update in WaveSpace": Writy proposes (PATCH /api/v1/reflections/{id}), the owner confirms in WaveSpace. */
final class ReflectionUpdateTest extends SessionTestCase
{
    private int $reflectionId;
    private int $transferId;

    protected function setUp(): void
    {
        parent::setUp();
        $sid = $this->finishedSession();
        $this->reflectionId = ReflectionService::save($this->pdo, $this->owner, $sid, 'Original', 'First draft.')['reflection']['id'];
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflectionId);
        ReflectionService::fetchForWrity($this->pdo, $this->reflectionId, $t['token']);   // Writy imported it
        $this->transferId = $t['transfer_id'];
    }

    private function propose(array $over = [], string $key = 'key-00000001'): array
    {
        return ReflectionService::requestUpdate($this->pdo, $this->reflectionId, $over + [
            'transfer_id' => $this->transferId, 'title' => 'Edited in Writy', 'body' => 'Second draft, written in Writy.',
            'expected_version' => 1,
        ], $key, 'https://writy.test/?page=story&id=1');
    }

    private function problem(callable $c): ApiProblem
    {
        try {
            $c();
        } catch (ApiProblem $e) {
            return $e;
        }
        $this->fail('Expected an API error');
    }

    private function reflection(): array
    {
        $st = $this->pdo->prepare('SELECT title, body, version FROM reflections WHERE id = :id');
        $st->execute([':id' => $this->reflectionId]);
        return $st->fetch();
    }

    public function testImportResponseCarriesTheVersion(): void
    {
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflectionId);
        $this->assertSame(1, ReflectionService::fetchForWrity($this->pdo, $this->reflectionId, $t['token'])['version']);
    }

    public function testProposalChangesNothingUntilTheOwnerConfirms(): void
    {
        $r = $this->propose();
        $this->assertTrue($r['created']);
        $this->assertSame('awaiting_confirmation', $r['update']['status']);
        $this->assertSame(['Original', 'First draft.', 1], array_values(array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $this->reflection())));
    }

    public function testOwnerAppliesAndVersionGoesUp(): void
    {
        $id = $this->propose()['update']['update_id'];
        $u = ReflectionService::decideUpdate($this->pdo, $this->owner, $id, true);
        $this->assertSame('applied', $u['status']);
        $this->assertSame(2, $u['applied_version']);
        $this->assertSame('https://writy.test/?page=story&id=1', $u['return_url']);
        $this->assertSame('Edited in Writy', $this->reflection()['title']);
        $this->assertSame(2, (int) $this->reflection()['version']);
        // double click: same answer, applied only once
        $again = ReflectionService::decideUpdate($this->pdo, $this->owner, $id, true);
        $this->assertSame('applied', $again['status']);
        $this->assertSame(2, (int) $this->reflection()['version']);
    }

    public function testOwnerCanReject(): void
    {
        $id = $this->propose()['update']['update_id'];
        $this->assertSame('rejected', ReflectionService::decideUpdate($this->pdo, $this->owner, $id, false)['status']);
        $this->assertSame('Original', $this->reflection()['title']);
    }

    public function testAnotherUserCanNeitherSeeNorDecide(): void
    {
        $id = $this->propose()['update']['update_id'];
        foreach ([fn () => ReflectionService::previewUpdate($this->pdo, $this->stranger, $id),
                  fn () => ReflectionService::decideUpdate($this->pdo, $this->stranger, $id, true)] as $call) {
            try {
                $call();
                $this->fail('Stranger got access');
            } catch (SessionDenied $e) {
                $this->assertStringContainsString('another WaveSpace account', $e->getMessage());
            }
        }
        $this->assertSame('Original', $this->reflection()['title']);
    }

    public function testPreviewShowsCurrentAndProposedText(): void
    {
        $p = ReflectionService::previewUpdate($this->pdo, $this->owner, $this->propose()['update']['update_id']);
        $this->assertSame('First draft.', $p['current']['body']);
        $this->assertSame('Second draft, written in Writy.', $p['proposed']['body']);
        $this->assertSame($this->sub, $p['subscription_id']);
    }

    public function testStaleVersionIsAConflictNotAnOverwrite(): void
    {
        $e = $this->problem(fn () => $this->propose(['expected_version' => 7]));
        $this->assertSame([409, 'version_conflict', ['current_version' => 1]], [$e->status, $e->errorCode, $e->extra]);
    }

    public function testChangeBetweenProposalAndConfirmationIsAConflict(): void
    {
        $first = $this->propose(['title' => 'A'], 'key-aaaaaaaa')['update']['update_id'];
        $this->pdo->exec("UPDATE reflections SET version = version + 1 WHERE id = {$this->reflectionId}");
        $this->assertSame('conflict', ReflectionService::decideUpdate($this->pdo, $this->owner, $first, true)['status']);
        $this->assertSame('Original', $this->reflection()['title']);
    }

    public function testRetryWithSameIdempotencyKeyReturnsTheSameProposal(): void
    {
        $a = $this->propose();
        $b = $this->propose();
        $this->assertFalse($b['created']);
        $this->assertSame($a['update']['update_id'], $b['update']['update_id']);
        $e = $this->problem(fn () => $this->propose(['body' => 'Something else']));
        $this->assertSame([422, 'idempotency_key_reused'], [$e->status, $e->errorCode]);
    }

    public function testRetryAfterTheDecisionReturnsTheFinalStatus(): void
    {
        $id = $this->propose()['update']['update_id'];
        $this->assertSame('applied', ReflectionService::decideUpdate($this->pdo, $this->owner, $id, true)['status']);
        $again = $this->propose();                         // same key, same content, after the owner said yes
        $this->assertFalse($again['created']);
        $this->assertSame([$id, 'applied', 2], [$again['update']['update_id'], $again['update']['status'], $again['update']['applied_version']]);
        // a final status never changes again
        $this->assertSame('applied', ReflectionService::decideUpdate($this->pdo, $this->owner, $id, false)['status']);
        $this->assertSame(2, (int) $this->reflection()['version']);
    }

    public function testIdsAndVersionsMustFitInPositive32Bit(): void
    {
        foreach ([['transfer_id' => 2147483648], ['expected_version' => 2147483648], ['transfer_id' => -1], ['expected_version' => 0]] as $bad) {
            $e = $this->problem(fn () => $this->propose($bad));
            $this->assertSame([422, 'invalid'], [$e->status, $e->errorCode], json_encode($bad));
        }
    }

    public function testNewerProposalReplacesTheOlderOne(): void
    {
        $old = $this->propose([], 'key-old00000')['update']['update_id'];
        $this->propose(['title' => 'Newer'], 'key-new00000');
        $this->assertSame('superseded', ReflectionService::decideUpdate($this->pdo, $this->owner, $old, true)['status']);
        $this->assertSame('Original', $this->reflection()['title']);
    }

    public function testExpiredProposalCannotBeApplied(): void
    {
        $id = $this->propose()['update']['update_id'];
        $this->pdo->exec("UPDATE reflection_updates SET expires_at = NOW() - INTERVAL '1 minute' WHERE id = $id");
        $this->assertSame('expired', ReflectionService::decideUpdate($this->pdo, $this->owner, $id, true)['status']);
        $this->assertSame('Original', $this->reflection()['title']);
    }

    public function testOnlyTheImportingTransferMayPropose(): void
    {
        // a transfer that Writy never used (= never imported) is not enough
        $unused = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflectionId)['transfer_id'];
        $this->assertSame(403, $this->problem(fn () => $this->propose(['transfer_id' => $unused]))->status);
        $this->assertSame(403, $this->problem(fn () => $this->propose(['transfer_id' => 999999999]))->status);
    }

    public function testValidationAndNotFound(): void
    {
        $e = $this->problem(fn () => $this->propose(['title' => '', 'expected_version' => 'x']));
        $this->assertSame([422, 'invalid'], [$e->status, $e->errorCode]);
        $this->assertSame(422, $this->problem(fn () => $this->propose([], 'short'))->status);
        $e = $this->problem(fn () => ReflectionService::requestUpdate($this->pdo, 999999999, [], 'key-00000001', null));
        $this->assertSame(404, $e->status);
        $this->assertSame(404, $this->problem(fn () => ReflectionService::updateStatus($this->pdo, 999999999))->status);
    }
}
