<?php declare(strict_types=1);

namespace App\Utils\Scoreboard;

use App\Entity\ContestProblem;

class Summary
{
    /** @var int[] */
    protected array $numberOfPoints = [];

    /** @var ProblemSummary[] */
    protected array $problems = [];

    /**
     * @param ContestProblem[] $problems
     */
    public function __construct(array $problems)
    {
        foreach (array_keys($problems) as $problemId) {
            $this->problems[$problemId] = new ProblemSummary();
        }
    }

    public function getNumberOfPoints(int $sortorder): int
    {
        return $this->numberOfPoints[$sortorder] ?? 0;
    }

    public function addNumberOfPoints(int $sortorder, int $numberOfPoints): void
    {
        if (!isset($this->numberOfPoints[$sortorder])) {
            $this->numberOfPoints[$sortorder] = 0;
        }
        $this->numberOfPoints[$sortorder] += $numberOfPoints;
    }

    /**
     * @return ProblemSummary[]
     */
    public function getProblems(): array
    {
        return $this->problems;
    }

    public function getProblem(int $problemId): ?ProblemSummary
    {
        return $this->problems[$problemId] ?? null;
    }
}
