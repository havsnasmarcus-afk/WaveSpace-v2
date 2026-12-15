<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../src/LockerService.php';
require_once __DIR__ . '/../src/LockerSessionService.php';
require_once __DIR__ . '/../src/ReflectionService.php';
require_once __DIR__ . '/../src/WrityClient.php';

/** Shared setup for the locker-session and reflection tests: two surfers, each with a booked locker. Rolled back. */
abstract class SessionTestCase extends TestCase
{
    protected PDO $pdo;
    protected int $owner;
    protected int $stranger;
    protected int $sub;
    protected int $strangerSub;

    protected function setUp(): void
    {
        $this->pdo = db();
        $this->pdo->beginTransaction();
        $this->owner = $this->user('owner');
        $this->stranger = $this->user('stranger');
        $this->sub = $this->book($this->owner);
        $this->strangerSub = $this->book($this->stranger);
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function user(string $name): int
    {
        $st = $this->pdo->prepare('INSERT INTO users (email, password_hash, full_name) VALUES (:e, :h, :n) RETURNING id');
        $st->execute([':e' => $name . uniqid() . '@test.dev', ':h' => password_hash('surfing123', PASSWORD_DEFAULT), ':n' => ucfirst($name)]);
        return (int) $st->fetchColumn();
    }

    private function book(int $userId): int
    {
        $loc = (int) $this->pdo->query("SELECT location_id FROM lockers WHERE size_category = 'shortboard' AND status = 'available'
                                         ORDER BY location_id LIMIT 1")->fetchColumn();
        return LockerService::book($this->pdo, $userId, $loc, 'shortboard', 1, '4242424242424242')['subscription_id'];
    }

    /** Opens and closes the owner's locker and returns the closed session id. */
    protected function finishedSession(): int
    {
        LockerSessionService::open($this->pdo, $this->sub, $this->owner);
        return LockerSessionService::close($this->pdo, $this->sub, $this->owner)['session']['id'];
    }
}
