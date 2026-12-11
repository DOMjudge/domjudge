<?php declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Problem;
use App\Entity\RemovedInterval;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use App\Entity\TeamCategory;
use App\Entity\User;
use App\Service\ScoreboardRenderCache;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Invalidates the shared scoreboard render cache when entities shown on the
 * scoreboard change. Score changes are handled by the ScoreboardService.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class ScoreboardCacheInvalidator implements ResetInterface
{
    private bool $invalidateAfterFlush = false;

    private const ENTITIES = [
        Contest::class,
        ContestProblem::class,
        Problem::class,
        RemovedInterval::class,
        Team::class,
        TeamAffiliation::class,
        TeamCategory::class,
        User::class,
    ];

    public function __construct(protected readonly ScoreboardRenderCache $renderCache) {}

    public function reset(): void
    {
        $this->invalidateAfterFlush = false;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        if ($this->affectsScoreboard($uow)) {
            $this->invalidateAfterFlush = true;
        }
    }

    public function postFlush(): void
    {
        if ($this->invalidateAfterFlush) {
            $this->invalidateAfterFlush = false;
            $this->renderCache->invalidate();
        }
    }

    private function affectsScoreboard(UnitOfWork $uow): bool
    {
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if ($this->isRelevant($entity)) {
                    return true;
                }
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($this->isRelevant($entity) && $this->isRelevantUpdate($entity, $uow->getEntityChangeSet($entity))) {
                return true;
            }
        }

        // Many-to-many relations, e.g. the categories of a team or the teams of a contest.
        foreach ([$uow->getScheduledCollectionUpdates(), $uow->getScheduledCollectionDeletions()] as $collections) {
            foreach ($collections as $collection) {
                if ($this->isRelevant($collection->getOwner())) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isRelevant(?object $entity): bool
    {
        foreach (self::ENTITIES as $class) {
            if ($entity instanceof $class) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    private function isRelevantUpdate(object $entity, array $changeSet): bool
    {
        $changedFields = array_keys($changeSet);
        if ($entity instanceof User) {
            foreach (['last_login', 'last_api_login'] as $field) {
                if (isset($changeSet[$field]) &&
                    (($changeSet[$field][0] === null) !== ($changeSet[$field][1] === null))) {
                    return true;
                }
            }
            return (bool)array_intersect($changedFields, ['team', 'enabled']);
        }

        if ($entity instanceof Team) {
            return (bool)array_diff($changedFields, ['judging_last_started']);
        }
        return true;
    }
}
