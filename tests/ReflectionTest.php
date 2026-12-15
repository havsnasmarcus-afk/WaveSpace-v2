<?php
declare(strict_types=1);

require_once __DIR__ . '/SessionTestCase.php';

/** US9 – reflection after a session, and the API Writy uses to import it (GET /api/v1/reflections/{id}). */
final class ReflectionTest extends SessionTestCase
{
    private function reflection(): int
    {
        $r = ReflectionService::save($this->pdo, $this->owner, $this->finishedSession(), 'Dawn patrol', 'Offshore wind, three good rides.');
        $this->assertSame([], $r['errors']);
        return $r['reflection']['id'];
    }

    private function apiError(callable $call): ApiProblem
    {
        try {
            $call();
        } catch (ApiProblem $e) {
            return $e;
        }
        $this->fail('Expected an API error');
    }

    // ---- saving --------------------------------------------------------------------------------

    public function testTitleAndBodyAreRequired(): void
    {
        $r = ReflectionService::save($this->pdo, $this->owner, $this->finishedSession(), '  ', '');
        $this->assertCount(2, $r['errors']);
        $this->assertNull($r['reflection']);
    }

    public function testOnlyAfterTheLockerIsClosed(): void
    {
        $open = LockerSessionService::open($this->pdo, $this->sub, $this->owner)['session']['id'];
        $r = ReflectionService::save($this->pdo, $this->owner, $open, 'Too early', 'Still in the water.');
        $this->assertStringContainsString('Close your locker first', $r['errors'][0]);
    }

    public function testCannotWriteOnAnotherUsersSession(): void
    {
        $r = ReflectionService::save($this->pdo, $this->stranger, $this->finishedSession(), 'Hijack', 'Not mine.');
        $this->assertSame(['That session does not belong to you.'], $r['errors']);
    }

    public function testOneReflectionPerSessionSavingAgainUpdatesIt(): void
    {
        $sid = $this->finishedSession();
        $a = ReflectionService::save($this->pdo, $this->owner, $sid, 'First', 'Draft');
        $b = ReflectionService::save($this->pdo, $this->owner, $sid, 'Second', 'Better draft');
        $this->assertSame($a['reflection']['id'], $b['reflection']['id']);
        $this->assertSame('Second', $b['reflection']['title']);
    }

    // ---- GET /api/v1/reflections/{id} ----------------------------------------------------------

    public function testValidRequestReturnsTheReflectionWithoutPersonalData(): void
    {
        $id = $this->reflection();
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $t['token']);

        $r = ReflectionService::fetchForWrity($this->pdo, $id, $t['token']);
        $this->assertSame($id, $r['id']);
        $this->assertSame($t['transfer_id'], $r['transfer_id']);
        $this->assertSame('Dawn patrol', $r['title']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $r['created_at']);
        $this->assertIsString($r['beach']['name']);
        $json = json_encode($r);
        foreach (['email', 'password', 'card', 'last4', 'pin', '@test.dev', 'Owner'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $json, "response leaks '$secret'");
        }
    }

    public function testTokenIsValidForThirtyMinutes(): void
    {
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflection());
        $st = $this->pdo->prepare('SELECT EXTRACT(EPOCH FROM expires_at - created_at)::int FROM writy_transfers WHERE id = :id');
        $st->execute([':id' => $t['transfer_id']]);
        $this->assertSame(30 * 60, (int) $st->fetchColumn());
    }

    public function testTokenIsStoredOnlyAsAHash(): void
    {
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $this->reflection());
        $st = $this->pdo->prepare('SELECT token_hash FROM writy_transfers WHERE id = :id');
        $st->execute([':id' => $t['transfer_id']]);
        $this->assertSame(hash('sha256', $t['token']), $st->fetchColumn());
    }

    public function testReusedTokenGives409(): void
    {
        $id = $this->reflection();
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        ReflectionService::fetchForWrity($this->pdo, $id, $t['token']);
        $e = $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, $id, $t['token']));
        $this->assertSame([409, 'token_used'], [$e->status, $e->errorCode]);
    }

    public function testExpiredTokenGives410(): void
    {
        $id = $this->reflection();
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        $this->pdo->prepare("UPDATE writy_transfers SET expires_at = NOW() - INTERVAL '1 minute' WHERE id = :id")
            ->execute([':id' => $t['transfer_id']]);
        $e = $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, $id, $t['token']));
        $this->assertSame([410, 'token_expired'], [$e->status, $e->errorCode]);
    }

    public function testNewTransferCancelsTheOldLink(): void
    {
        $id = $this->reflection();
        $old = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        $new = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        $e = $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, $id, $old['token']));
        $this->assertSame(410, $e->status);
        $this->assertSame($id, ReflectionService::fetchForWrity($this->pdo, $id, $new['token'])['id']);
    }

    public function testTokenForAnotherUsersReflectionGives403(): void
    {
        $mine = $this->reflection();
        // the stranger finishes their own session and starts a transfer for it
        LockerSessionService::open($this->pdo, $this->strangerSub, $this->stranger);
        $sid = LockerSessionService::close($this->pdo, $this->strangerSub, $this->stranger)['session']['id'];
        $theirs = ReflectionService::save($this->pdo, $this->stranger, $sid, 'Theirs', 'Their text')['reflection']['id'];
        $t = ReflectionService::createTransfer($this->pdo, $this->stranger, $theirs);

        $e = $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, $mine, $t['token']));
        $this->assertSame([403, 'token_mismatch'], [$e->status, $e->errorCode]);
        // ... and the stranger's token was not burnt by the failed attempt
        $this->assertSame($theirs, ReflectionService::fetchForWrity($this->pdo, $theirs, $t['token'])['id']);
    }

    public function testMissingOrMadeUpTokenGives403(): void
    {
        $id = $this->reflection();
        foreach (['', 'abc', str_repeat('0', 64)] as $bad) {
            $this->assertSame(403, $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, $id, $bad))->status);
        }
    }

    public function testUnknownReflectionGives404(): void
    {
        $e = $this->apiError(fn () => ReflectionService::fetchForWrity($this->pdo, 999999999, str_repeat('a', 64)));
        $this->assertSame([404, 'not_found'], [$e->status, $e->errorCode]);
    }

    public function testCannotStartATransferForSomeoneElsesReflection(): void
    {
        $id = $this->reflection();
        $this->expectException(SessionDenied::class);
        ReflectionService::createTransfer($this->pdo, $this->stranger, $id);
    }

    // ---- after the import ----------------------------------------------------------------------

    public function testImportedReflectionIsLockedSoNoDuplicateIsCreated(): void
    {
        $id = $this->reflection();
        $t = ReflectionService::createTransfer($this->pdo, $this->owner, $id);
        ReflectionService::fetchForWrity($this->pdo, $id, $t['token']);
        ReflectionService::recordWrityStatus($this->pdo, $t['transfer_id'], 'imported', 'https://writy.test/?page=story&id=1');

        $sid = (int) $this->pdo->query("SELECT session_id FROM reflections WHERE id = $id")->fetchColumn();
        $r = ReflectionService::save($this->pdo, $this->owner, $sid, 'Edit', 'Changed');
        $this->assertStringContainsString('continue writing it there', $r['errors'][0]);

        $h = LockerSessionService::history($this->pdo, $this->owner)[$this->sub][0]['reflection'];
        $this->assertSame('imported', $h['writy_status']);
        $this->assertSame('https://writy.test/?page=story&id=1', $h['continue_url']);
    }

    public function testWrityBeingDownNeverLosesTheReflection(): void
    {
        // "Save to Writy" always saves locally first; when Writy then fails nothing is rolled back
        $id = $this->reflection();
        $client = new WrityClient('https://writy.test', 'k', new ArrayStoryCache(), function () {
            throw new RuntimeException('Operation timed out after 10 seconds');
        });
        try {
            $client->importStatus(1);
            $this->fail('Writy should be unavailable');
        } catch (WrityUnavailable $e) {
            $this->assertStringContainsString('did not answer in time', $e->getMessage());
        }
        $st = $this->pdo->prepare('SELECT title FROM reflections WHERE id = :id');
        $st->execute([':id' => $id]);
        $this->assertSame('Dawn patrol', $st->fetchColumn());
    }
}
