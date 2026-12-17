<?php declare(strict_types=1);

namespace App\Controller\Jury;

use App\Attribute\ReleaseSessionLock;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use App\Entity\TeamCategory;
use App\Service\BalloonService;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression("is_granted('ROLE_ADMIN') or is_granted('ROLE_BALLOON')"))]
#[Route(path: '/jury')]
class BalloonController extends AbstractController
{
    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly EventLogService $eventLogService
    ) {}

    /**
     * @param array<string, array<string>> $filters
     * @param int[] $defaultCategories
     */
    private function areDefault(array $filters, array $defaultCategories): bool {
        if (isset($filters['affiliation-id'])) {
            return false;
        }
        if (isset($filters['location-str'])) {
            return false;
        }
        if (!isset($filters['category-id'])) {
            return false;
        }
        if ($filters['category-id'] == $defaultCategories) {
            return true;
        }
        return false;
    }

    // Legacy route - redirects to contest-scoped route
    #[Route(path: '/balloons', name: 'jury_balloons_legacy')]
    public function legacyIndexAction(): Response
    {
        if (((int)$this->config->get('minimum_number_of_balloons')) !== 0) {
            $this->addFlash('warning', 'Minimum number of balloons is enabled, this leads to data inconsistencies and/or information leaking during the freeze. Can be disabled in the "Configuration settings".');
        }

        $contest = $this->dj->getCurrentContest();
        if (!$contest) {
            $this->addFlash('warning', 'Please select a contest first to view balloons.');
            return $this->redirectToRoute('jury_index');
        }
        return $this->redirectToRoute('jury_balloons', ['contestId' => $contest->getExternalid()]);
    }

    #[Route(path: '/contests/{contestId}/balloons', name: 'jury_balloons')]
    #[ReleaseSessionLock]
    public function indexAction(string $contestId, BalloonService $balloonService): Response
    {
        $contest = $this->dj->getContestByExternalId($contestId);

        $balloons_table = $balloonService->collectBalloonTable($contest);
        $teamSummary = $balloonService->collectTeamBalloonSummary($balloons_table);

        // Add CSS class and actions.
        foreach ($balloons_table as $element) {
            if ($element['data']['done']) {
                $cssclass = 'disabled';
                $balloonactions = [[]];
            } else {
                $cssclass = null;
                $balloonactions = [[
                    'icon' => 'running',
                    'title' => 'mark balloon as done',
                    'link' => $this->generateUrl('jury_balloons_setdone', [
                        'contestId' => $contestId,
                        'balloonId' => $element['data']['balloonid'],
                    ])]];
            }
            $element['data']['actions'] = $balloonactions;
            $element['data']['cssclass'] = $cssclass;
        }

        // Load preselected filters
        $filters              = Utils::jsonDecode((string)$this->dj->getCookie('domjudge_balloonsfilter') ?: '[]');
        $haveFilters          = $this->dj->getCookie('domjudge_balloonsfilter') != null;
        $filteredAffiliations = [];
        $filteredLocations    = [];
        $filteredCategories   = [];
        if (isset($filters['affiliation-id'])) {
            /** @var TeamAffiliation[] $filteredAffiliations */
            $filteredAffiliations = $this->em->createQueryBuilder()
                ->from(TeamAffiliation::class, 'a')
                ->select('a')
                ->where('a.externalid IN (:affilIds)')
                ->setParameter('affilIds', $filters['affiliation-id'])
                ->getQuery()
                ->getResult();
        }
        if (isset($filters['location-str'])) {
            /** @var Team[] $filteredLocations */
            $filteredLocations = $this->em->createQueryBuilder()
                ->from(Team::class, 'a', 'a.location')
                ->select('a')
                ->where('a.location IN (:locations)')
                ->setParameter('locations', $filters['location-str'])
                ->getQuery()
                ->getResult();
        }
        if (!$haveFilters) {
            /** @var TeamCategory[] $filteredCategories */
            $filteredCategories = $this->em->createQueryBuilder()
                ->from(TeamCategory::class, 'c')
                ->select('c')
                ->where('c.visible = true')
                ->andWhere('BIT_AND(c.types, :scoring) = :scoring')
                ->setParameter('scoring', TeamCategory::TYPE_SCORING)
                ->getQuery()
                ->getResult();
            /** @var TeamCategory[] $availableCategories */
            $availableCategories = $this->em->createQueryBuilder()
                ->from(TeamCategory::class, 'c')
                ->select('c')
                ->where('c.visible = false')
                ->andWhere('BIT_AND(c.types, :scoring) = :scoring')
                ->setParameter('scoring', TeamCategory::TYPE_SCORING)
                ->getQuery()
                ->getResult();
        } elseif (isset($filters['category-id'])) {
            /** @var TeamCategory[] $filteredCategories */
            $filteredCategories = $this->em->createQueryBuilder()
                ->from(TeamCategory::class, 'c')
                ->select('c')
                ->where('c.externalid IN (:categories)')
                ->andWhere('BIT_AND(c.types, :scoring) = :scoring')
                ->setParameter('categories', $filters['category-id'])
                ->setParameter('scoring', TeamCategory::TYPE_SCORING)
                ->getQuery()
                ->getResult();
            /** @var TeamCategory[] $availableCategories */
            $availableCategories = $this->em->createQueryBuilder()
                ->from(TeamCategory::class, 'c')
                ->select('c')
                ->where('c.externalid NOT IN (:categories)')
                ->andWhere('BIT_AND(c.types, :scoring) = :scoring')
                ->setParameter('categories', $filters['category-id'])
                ->setParameter('scoring', TeamCategory::TYPE_SCORING)
                ->getQuery()
                ->getResult();
        } else {
            /** @var TeamCategory[] $availableCategories */
            $availableCategories = $this->em->createQueryBuilder()
                ->from(TeamCategory::class, 'c')
                ->select('c')
                ->where('BIT_AND(c.types, :scoring) = :scoring')
                ->setParameter('scoring', TeamCategory::TYPE_SCORING)
                ->getQuery()
                ->getResult();
        }
        $defaultCategories = $this->em->createQueryBuilder()
            ->from(TeamCategory::class, 'c')
            ->select('c.externalid')
            ->where('c.visible = true')
            ->andWhere('BIT_AND(c.types, :scoring) = :scoring')
            ->setParameter('scoring', TeamCategory::TYPE_SCORING)
            ->getQuery()
            ->getArrayResult();
        $defaultCategories = array_column($defaultCategories, "externalid");

        return $this->render('jury/balloons.html.twig', [
            'contestId' => $contestId,
            'refresh' => [
                'after' => 60,
                'url' => $this->generateUrl('jury_balloons', ['contestId' => $contestId]),
                'ajax' => true
            ],
            'isfrozen' => isset($contest->getState()->frozen),
            'hasFilters' => !$this->areDefault($filters, $defaultCategories),
            'filteredAffiliations' => $filteredAffiliations,
            'filteredLocations' => $filteredLocations,
            'filteredCategories' => $filteredCategories,
            'availableCategories' => $availableCategories,
            'defaultCategories' => $defaultCategories,
            'balloons' => $balloons_table,
            'teamSummary' => $teamSummary,
        ]);
    }

    #[Route(path: '/contests/{contestId}/balloons/{balloonId}/done', name: 'jury_balloons_setdone', methods: ['POST'])]
    public function setDoneAction(string $contestId, int $balloonId, BalloonService $balloonService): RedirectResponse
    {
        $this->dj->getContestByExternalId($contestId); // Validate contest exists
        $balloonService->setDone($balloonId);

        return $this->redirectToRoute("jury_balloons", ['contestId' => $contestId]);
    }

    #[Route(path: '/contests/{contestId}/balloons/{balloonId}/undone', name: 'jury_balloons_setundone', methods: ['POST'])]
    public function setUndoneAction(string $contestId, int $balloonId, BalloonService $balloonService): RedirectResponse
    {
        $this->dj->getContestByExternalId($contestId); // Validate contest exists
        $balloonService->setUndone($balloonId);

        return $this->redirectToRoute("jury_balloons", ['contestId' => $contestId]);
    }

    #[Route(path: '/contests/{contestId}/balloons/multiple', name: 'jury_balloons_setmultiple', methods: ['POST'])]
    public function setMultipleAction(Request $request, string $contestId, BalloonService $balloonService): RedirectResponse
    {
        $this->dj->getContestByExternalId($contestId); // Validate contest exists
        $balloonIds = $request->request->all('balloonIds');
        if ($request->request->get('action') === 'Mark selected as done') {
            $balloonService->setDone($balloonIds);
        } else {
            $balloonService->setUndone($balloonIds);
        }

        return $this->redirectToRoute("jury_balloons", ['contestId' => $contestId]);
    }
}
