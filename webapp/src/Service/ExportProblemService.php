<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Problem;
use App\Entity\ProblemAttachment;
use App\Entity\Submission;
use App\Entity\SubmissionFile;
use App\Entity\Testcase;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

class ExportProblemService
{
    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly DOMJudgeService $dj,
    ) {
    }

    public function exportProblem(Problem $problem, ?Contest $contest = null): StreamedResponse
    {
        // This might take a while.
        Utils::extendMaxExecutionTime(300);

        /** @var ContestProblem|null $contestProblem */
        $contestProblem = null;
        if ($contest !== null) {
            $contestProblem = $this->em->getRepository(ContestProblem::class)->find([
                'contest' => $contest,
                'problem' => $problem,
            ]);
        }

        // Build up INI data.
        $iniData = [
            'timelimit' => $problem->getTimelimit(),
            'special_run' => $problem->getRunExecutable()?->getExecid(),
            'special_compare' => $problem->getCompareExecutable()?->getExecid(),
            'color' => $contestProblem?->getColor(),
        ];

        $iniString = "";
        foreach ($iniData as $key => $value) {
            if (!empty($value)) {
                $iniString .= $key . "='" . $value . "'\n";
            }
        }

        // Build up YAML.
        $yaml = ['name' => $problem->getName()];
        // The problem package format expects the types space separated, while
        // we keep them comma separated for display purposes.
        $yaml['type'] = str_replace(', ', ' ', $problem->getTypesAsString());
        // Note that we keep writing the deprecated `validation` key for
        // backwards compatibility. It cannot express every combination of
        // types, which is exactly why the format replaced it with `type`.
        if (!empty($problem->getCompareExecutable())) {
            $yaml['validation'] = 'custom';
        } elseif ($problem->isInteractiveProblem() && !empty($problem->getRunExecutable())) {
            $yaml['validation'] = 'custom interactive';
        }

        if (!empty($problem->getSpecialCompareArgs())) {
            $yaml['validator_flags'] = $problem->getSpecialCompareArgs();
        }
        if (!empty($problem->getMemlimit())) {
            $yaml['limits']['memory'] = (int)round($problem->getMemlimit() / 1024);
        }
        if (!empty($problem->getOutputlimit())) {
            $yaml['limits']['output'] = (int)round($problem->getOutputlimit() / 1024);
        }
        if ($problem->isMultipassProblem()) {
            $yaml['limits']['validation_passes'] = $problem->getMultipassLimit();
        }

        $yamlString = '# Problem exported by DOMjudge on ' . date('c') . "\n" . Yaml::dump($yaml);

        $zip = new ZipArchive();
        if (!($tempFilename = tempnam($this->dj->getDomjudgeTmpDir(), "export-"))) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary file.');
        }

        $res = $zip->open($tempFilename, ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary zip file.');
        }
        $zip->addFromString('domjudge-problem.ini', $iniString);
        $zip->addFromString('problem.yaml', $yamlString);

        if (!empty($problem->getProblemstatement())) {
            $zip->addFromString(
                'problem.' . $problem->getProblemstatementType(),
                $problem->getProblemstatement()
            );
        }

        /** @var ProblemAttachment[] $attachments */
        $attachments = $this->em->createQueryBuilder()
            ->from(ProblemAttachment::class, 'a')
            ->join('a.content', 'c')
            ->select('a', 'c')
            ->andWhere('a.problem = :problem')
            ->setParameter('problem', $problem)
            ->getQuery()
            ->getResult();
        foreach ($attachments as $attachment) {
            $attachmentContent = $attachment->getContent();
            if ($attachmentContent === null) {
                continue;
            }
            $filename = sprintf('attachments/%s', $attachment->getName());
            $zip->addFromString($filename, $attachmentContent->getContent());
            $mode = $attachmentContent->isExecutable() ? '100755' : '100644';
            $zip->setExternalAttributesName(
                $filename,
                ZipArchive::OPSYS_UNIX,
                octdec($mode) << 16
            );
        }

        $compareExecutable = null;
        if ($problem->getCompareExecutable()) {
            $compareExecutable = $problem->getCompareExecutable();
        } elseif ($problem->isInteractiveProblem()) {
            $compareExecutable = $problem->getRunExecutable();
        }
        if ($compareExecutable) {
            foreach ($compareExecutable->getImmutableExecutable()->getFiles() as $file) {
                $filename = sprintf('output_validators/%s/%s', $compareExecutable->getExecid(), $file->getFilename());
                $zip->addFromString($filename, $file->getFileContent());
                if ($file->isExecutable()) {
                    // 100755 = regular file, executable
                    $zip->setExternalAttributesName(
                        $filename,
                        ZipArchive::OPSYS_UNIX,
                        octdec('100755') << 16
                    );
                }
            }
        }

        foreach ([true, false] as $isSample) {
            /** @var Testcase[] $testcases */
            $testcases = $this->em->createQueryBuilder()
                ->from(Testcase::class, 't')
                ->join('t.content', 'c')
                ->select('t', 'c')
                ->andWhere('t.problem = :problem')
                ->andWhere('t.sample = :sample')
                ->setParameter('problem', $problem)
                ->setParameter('sample', $isSample)
                ->orderBy('t.ranknumber')
                ->getQuery()
                ->getResult();
            $this->addTestcasesToZip($testcases, $zip, $isSample);
        }

        if ($contest !== null) {
            /** @var Submission[] $solutions */
            $solutions = $this->em->createQueryBuilder()
                ->from(Submission::class, 's')
                ->select('s')
                ->andWhere('s.problem = :problem')
                ->andWhere('s.contest = :contest')
                ->andWhere('s.expected_results IS NOT NULL')
                ->setParameter('problem', $problem)
                ->setParameter('contest', $contest)
                ->getQuery()
                ->getResult();

            foreach ($solutions as $solution) {
                $results = $solution->getExpectedResults() ?? [];
                // Only support single outcome solutions.
                if (count($results) !== 1) {
                    continue;
                }

                $result = reset($results);

                $problemResult = null;

                foreach (SubmissionService::PROBLEM_RESULT_REMAP as $key => $val) {
                    if (trim(mb_strtoupper($result)) === $val) {
                        $problemResult = mb_strtolower($key);
                    }
                }

                if ($problemResult === null) {
                    // Unsupported result.
                    continue;
                }

                // NOTE: we store *all* submissions inside a subdirectory, also
                // single-file submissions. This is to prevent filename clashes
                // since we can't change the filename to something unique, since
                // that could break e.g. Java sources, even if _we_ support this
                // by default.
                $directory = sprintf('submissions/%s/%s/', $problemResult, $solution->getExternalid());
                /** @var SubmissionFile $source */
                foreach ($solution->getFiles() as $source) {
                    $zip->addFromString($directory . $source->getFilename(), $source->getSourcecode());
                }
            }
        }
        $zip->close();

        if ($contestProblem && $contestProblem->getShortname()) {
            $zipFilename = sprintf('%s.zip', $contestProblem->getShortname());
        } else {
            $zipFilename = sprintf('%s.zip', $problem->getExternalid());
        }

        return Utils::streamZipFile($tempFilename, $zipFilename);
    }

    /**
     * @param Testcase[] $testcases
     */
    private function addTestcasesToZip(array $testcases, ZipArchive $zip, bool $isSample): void
    {
        // Verify whether order of original filenames matches order of testcases by rank.
        // If so, prefer their original name, otherwise replace the name with the rank to ensure same order.
        $prev = null;
        $isStillSorted = true;
        foreach ($testcases as $testcase) {
            if ($prev !== null && $prev >= $testcase->getOrigInputFilename()) {
                $isStillSorted = false;
                break;
            }
            $prev = $testcase->getOrigInputFilename();
        }

        $formatString = sprintf('data/%%s/%%0%dd', ceil(log10(count($testcases) + 1)));
        $rankInGroup = 0;
        foreach ($testcases as $testcase) {
            $rankInGroup++;
            if ($isStillSorted) {
                $filenamePrefix = sprintf("data/%s/%s", $isSample ? 'sample' : 'secret', $testcase->getOrigInputFilename());
            } else {
                $filenamePrefix = sprintf($formatString, $isSample ? 'sample' : 'secret', $rankInGroup);
            }
            $zip->addFromString($filenamePrefix . '.in', $testcase->getContent()->getInput());
            $zip->addFromString($filenamePrefix . '.ans', $testcase->getContent()->getOutput());

            if (!empty($testcase->getDescription(true))) {
                $description = $testcase->getDescription(true);
                if (!str_contains($description, "\n")) {
                    $description .= "\n";
                }
                $zip->addFromString($filenamePrefix . '.desc', $description);
            }

            if (!empty($testcase->getContent()->getInteraction())) {
                $zip->addFromString(
                    $filenamePrefix . '.interaction',
                    $testcase->getContent()->getInteraction()
                );
            }

            if (!empty($testcase->getImageType())) {
                $zip->addFromString(
                    $filenamePrefix . '.' . $testcase->getImageType(),
                    $testcase->getContent()->getImage()
                );
            }
        }
    }
}
