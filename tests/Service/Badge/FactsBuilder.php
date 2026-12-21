<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Service\Badge\Fact\ActivityFact;
use App\Service\Badge\Fact\BadgeFacts;
use App\Service\Badge\Fact\SessionFact;
use App\Service\Badge\Fact\SetFact;

/**
 * Des faits écrits à la main pour tester les règles sans base : c'est tout
 * l'intérêt qu'elles soient pures. Les heures sont données à Paris.
 */
final class FactsBuilder
{
    /** @var list<SessionFact> */
    private array $sessions = [];

    /** @var list<ActivityFact> */
    private array $activities = [];

    /** @var array<int, array{load: float, reps: int, hold: int}> */
    private array $priorBests = [];

    private ?\DateTimeImmutable $lastBefore = null;

    /** @var list<array{at: \DateTimeImmutable, proof: list<string>}> */
    private array $planWeeks = [];

    /** @var list<array{page: string, at: \DateTimeImmutable, proof: string}> */
    private array $visits = [];

    private int $nextId = 1;

    public function __construct(
        private readonly User $user = new User(),
        private readonly string $launch = '2026-12-01',
        private readonly string $now = '2027-12-31 23:00',
    ) {
    }

    public static function at(string $local): \DateTimeImmutable
    {
        return new \DateTimeImmutable($local, new \DateTimeZone('Europe/Paris'));
    }

    /**
     * @param list<SetFact> $sets
     */
    public function session(string $local, array $sets = [], ?int $live = null, ?int $feeling = null, ?int $root = null, ?string $copiedFromDay = null, bool $knownTime = true): self
    {
        $at = self::at($local);
        $id = $this->nextId++;
        $this->sessions[] = new SessionFact(
            id: $id,
            uuid: sprintf('00000000-0000-7000-8000-%012d', $id),
            moment: $knownTime ? $at : null,
            at: $at,
            liveSeconds: $live,
            feeling: $feeling,
            workoutRootId: $root,
            copiedFromDay: $copiedFromDay,
            sets: $sets,
            activityIds: [],
        );

        return $this;
    }

    public function activity(string $local, ActivityType $type, ?int $meters = null, ?int $elevation = null): self
    {
        $this->activities[] = new ActivityFact($this->nextId++, $type, self::at($local), $meters, 3600, $elevation);

        return $this;
    }

    public function priorBest(int $exerciseId, float $load = 0, int $reps = 0, int $hold = 0): self
    {
        $this->priorBests[$exerciseId] = ['load' => $load, 'reps' => $reps, 'hold' => $hold];

        return $this;
    }

    public function lastBefore(string $local): self
    {
        $this->lastBefore = self::at($local);

        return $this;
    }

    public function heldPlanWeek(string $local): self
    {
        $this->planWeeks[] = ['at' => self::at($local), 'proof' => ['week']];

        return $this;
    }

    public function visit(string $local, string $page): self
    {
        $this->visits[] = ['page' => $page, 'at' => self::at($local), 'proof' => 'visit'];

        return $this;
    }

    /** @param list<string> $areas */
    public static function set(?int $exerciseId, ?string $refKey = null, ?int $reps = 5, ?float $kg = null, ?int $seconds = null, array $areas = []): SetFact
    {
        return new SetFact($exerciseId, $refKey, $reps, $kg, $seconds, $areas);
    }

    public function build(): BadgeFacts
    {
        return new BadgeFacts(
            user: $this->user,
            launch: self::at($this->launch),
            now: self::at($this->now),
            sessions: $this->sessions,
            activities: $this->activities,
            priorBests: $this->priorBests,
            lastSessionBeforeLaunch: $this->lastBefore,
            heldPlanWeeks: $this->planWeeks,
            achievedGoals: [],
            copiesByFriends: [],
            visits: $this->visits,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param list<float>|null     $tiers
     */
    public static function badge(BadgeRule $rule, array $params = [], ?array $tiers = null, BadgeFamily $family = BadgeFamily::FEAT): Badge
    {
        return (new Badge('test', null !== $tiers && \count($tiers) > 1 ? BadgeFamily::TIER : $family, $rule, 'Test', 'Test'))
            ->setParams($params)
            ->setTiers($tiers);
    }
}
