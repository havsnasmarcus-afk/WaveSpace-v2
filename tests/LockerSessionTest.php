<?php
declare(strict_types=1);

require_once __DIR__ . '/SessionTestCase.php';

/** US8 – simulated open / close of the locker. */
final class LockerSessionTest extends SessionTestCase
{
    public function testOwnerCanOpenAndClose(): void
    {
        $open = LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        $this->assertTrue($open['changed']);
        $this->assertTrue($open['session']['is_open']);
        $this->assertNotEmpty($open['session']['opened_at']);

        $closed = LockerSessionService::close($this->pdo, $this->sub, $this->owner);
        $this->assertTrue($closed['changed']);
        $this->assertFalse($closed['session']['is_open']);
        $this->assertSame($open['session']['id'], $closed['session']['id']);
        $this->assertNull(LockerSessionService::openSession($this->pdo, $this->sub));
    }

    public function testDoubleClickOnOpenDoesNotCreateASecondSession(): void
    {
        $a = LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        $b = LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        $this->assertFalse($b['changed']);
        $this->assertSame($a['session']['id'], $b['session']['id']);
        $n = $this->pdo->prepare('SELECT COUNT(*) FROM locker_sessions WHERE subscription_id = :s');
        $n->execute([':s' => $this->sub]);
        $this->assertSame(1, (int) $n->fetchColumn());
    }

    public function testDoubleClickOnCloseKeepsTheFirstCloseTime(): void
    {
        LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        $a = LockerSessionService::close($this->pdo, $this->sub, $this->owner);
        $b = LockerSessionService::close($this->pdo, $this->sub, $this->owner);
        $this->assertFalse($b['changed']);
        $this->assertSame($a['session']['closed_at'], $b['session']['closed_at']);
    }

    public function testDatabaseRefusesTwoOpenSessionsForOneLocker(): void
    {
        LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        $this->pdo->exec('SAVEPOINT dup');
        try {
            $this->pdo->prepare('INSERT INTO locker_sessions (subscription_id, user_id) VALUES (:s, :u)')
                ->execute([':s' => $this->sub, ':u' => $this->owner]);
            $this->fail('Second open session was accepted');
        } catch (PDOException $e) {
            $this->assertSame('23505', $e->getCode()); // unique_violation
        }
        $this->pdo->exec('ROLLBACK TO SAVEPOINT dup');
    }

    public function testOnlyTheOwnerCanOpen(): void
    {
        $this->expectException(SessionDenied::class);
        LockerSessionService::open($this->pdo, $this->sub, $this->stranger);
    }

    public function testOnlyTheOwnerCanClose(): void
    {
        LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        try {
            LockerSessionService::close($this->pdo, $this->sub, $this->stranger);
            $this->fail('Stranger closed the locker');
        } catch (SessionDenied $e) {
            $this->assertNotNull(LockerSessionService::openSession($this->pdo, $this->sub), 'locker must still be open');
        }
    }

    public function testRevokedLockerCannotBeOpened(): void
    {
        LockerService::revoke($this->pdo, $this->sub, $this->owner);
        $this->expectException(SessionDenied::class);
        LockerSessionService::open($this->pdo, $this->sub, $this->owner);
    }

    public function testCloseWithoutOpenIsRefused(): void
    {
        $this->expectException(SessionDenied::class);
        LockerSessionService::close($this->pdo, $this->sub, $this->owner);
    }

    public function testHistoryListsSessionsWithTheirReflection(): void
    {
        $sid = $this->finishedSession();
        ReflectionService::save($this->pdo, $this->owner, $sid, 'Glassy', 'Waist high and clean.');
        $h = LockerSessionService::history($this->pdo, $this->owner);
        $this->assertSame($sid, $h[$this->sub][0]['id']);
        $this->assertSame('Glassy', $h[$this->sub][0]['reflection']['title']);
        $this->assertSame('not_sent', $h[$this->sub][0]['reflection']['writy_status']);
        $this->assertArrayNotHasKey($this->strangerSub, $h, 'history must only contain my own lockers');
    }
}
