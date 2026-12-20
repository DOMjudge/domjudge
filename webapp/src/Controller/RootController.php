<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\AuthorizedUserService;
use App\Service\ClarificationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Extra\Markdown\MarkdownRuntime;

#[Route(path: '')]
class RootController extends BaseController
{
    public function __construct(
        protected readonly AuthorizedUserService $authService,
        DOMJudgeService $dj,
        EntityManagerInterface $em,
        EventLogService $eventLog,
        KernelInterface $kernel,
    ) {
        parent::__construct($em, $eventLog, $dj, $kernel);
    }

    #[Route(path: '', name: 'root')]
    public function redirectAction(AuthorizationCheckerInterface $authorizationChecker): RedirectResponse
    {
        if ($authorizationChecker->isGranted('IS_AUTHENTICATED_FULLY')) {
            if ($this->authService->checkRole('jury')) {
                return $this->redirectToRoute('jury_index');
            }
            if ($this->authService->checkRole('team', false)) {
                return $this->redirectToRoute('team_index');
            }
            if ($this->authService->checkRole('balloon')) {
                return $this->redirectToRoute('jury_balloons_legacy');
            }
            if ($this->authService->checkRole('clarification_rw')) {
                return $this->redirectToRoute('jury_clarifications_legacy');
            }
        }
        return $this->redirectToRoute('public_index');
    }

    #[Route(path: '/doc/manual/html/index.html', name: 'redirect_docsadmin')]
    public function docsadmin(): RedirectResponse {
        return $this->redirect('https://www.domjudge.org/docs/manual/index.html');
    }

    #[Route(path: '/doc/manual/domjudge-team-manual.pdf', name: 'redirect_docsteam')]
    public function docsteam(): RedirectResponse {
        return $this->redirect('https://www.domjudge.org/docs/manual/team.html');
    }

    #[Route(path: '/markdown-preview', name: 'markdown_preview', methods: ['POST'])]
    public function markdownPreview(
        Request $request,
        ClarificationService $clarificationService,
        #[Autowire(service: 'twig.runtime.markdown')]
        MarkdownRuntime $markdownRuntime,
        HtmlSanitizerInterface $appClarificationSanitizer,
    ): JsonResponse {
        $message = $request->request->get('message');
        if ($message === null) {
            throw new BadRequestHttpException('A message is required');
        }
        $maxLength = $clarificationService->getClarificationMaximumBodyLength();
        if ($maxLength > 0 && ($length = mb_strlen($message)) > $maxLength) {
            throw new BadRequestHttpException(
                sprintf('Clarification body is too long: %d characters, maximum is %d.', $length, $maxLength)
            );
        }
        return new JsonResponse(['html' => $appClarificationSanitizer->sanitize($markdownRuntime->convert($message))]);
    }
}
