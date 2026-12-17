<?php declare(strict_types=1);

namespace App\Command;

use App\DataTransferObject\Award;
use App\Service\Compare\AwardCompareService;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * @extends AbstractCompareCommand<Award[]>
 */
#[AsCommand(
    name: 'compare:awards',
    description: 'Compare awards between two files'
)]
class CompareAwardsCommand extends AbstractCompareCommand
{
    public function __construct(
        AwardCompareService $compareService
    ) {
        parent::__construct($compareService);
    }
}
