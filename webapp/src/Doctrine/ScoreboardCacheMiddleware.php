<?php declare(strict_types=1);

namespace App\Doctrine;

use App\Service\ScoreboardRenderCache;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

// Stay outside DAMA's test transaction so application commits publish invalidations.
#[AsMiddleware(priority: -100)]
class ScoreboardCacheMiddleware implements Middleware
{
    public function __construct(
        #[AutowireServiceClosure(ScoreboardRenderCache::class)]
        private readonly \Closure $renderCache,
    ) {}

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->renderCache) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly \Closure $renderCache)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->renderCache) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly \Closure $renderCache)
                    {
                        parent::__construct($connection);
                    }

                    public function beginTransaction(): void
                    {
                        parent::beginTransaction();
                        ($this->renderCache)()->transactionStarted();
                    }

                    public function commit(): void
                    {
                        try {
                            parent::commit();
                        } finally {
                            ($this->renderCache)()->transactionCommitted();
                        }
                    }

                    public function rollBack(): void
                    {
                        try {
                            parent::rollBack();
                        } finally {
                            ($this->renderCache)()->transactionRolledBack();
                        }
                    }
                };
            }
        };
    }
}
