<?php

declare(strict_types=1);

namespace Flowpack\DecoupledContentStore\Controller;

use Flowpack\DecoupledContentStore\BackendUi\BackendDateFormatter;
use Flowpack\DecoupledContentStore\BackendUi\BackendUiDataService;
use Flowpack\DecoupledContentStore\BackendUi\WorkerErrorLogAggregator;
use Flowpack\DecoupledContentStore\ContentReleaseManager;
use Flowpack\DecoupledContentStore\Core\AutomaticReleaseSwitchService;
use Flowpack\DecoupledContentStore\Core\Domain\ValueObject\ContentReleaseIdentifier;
use Flowpack\DecoupledContentStore\Core\Domain\ValueObject\PrunnerJobId;
use Flowpack\DecoupledContentStore\Core\Domain\ValueObject\RedisInstanceIdentifier;
use Flowpack\DecoupledContentStore\Core\Infrastructure\ContentReleaseLogger;
use Flowpack\DecoupledContentStore\Core\Infrastructure\RedisClientManager;
use Flowpack\DecoupledContentStore\Core\RedisPruneService;
use Flowpack\DecoupledContentStore\Exception;
use Flowpack\DecoupledContentStore\QuickPublish\Dto\NodeIdentifiers;
use Flowpack\DecoupledContentStore\QuickPublish\QuickPublishPreviewService;
use Flowpack\DecoupledContentStore\ReleaseSwitch\Infrastructure\RedisReleaseSwitchService;
use Flowpack\DecoupledContentStore\Transfer\ContentReleaseCleaner;
use Flowpack\Prunner\PrunnerApiService;
use Flowpack\Prunner\ValueObject\PipelineName;
use GuzzleHttp\Psr7\Response;
use Neos\Error\Messages\Message;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\BackendUserTranslationTrait;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Output\BufferedOutput;

final class BackendController extends ActionController
{
    use BackendUserTranslationTrait;

    protected $defaultViewObjectName = FusionView::class;

    /**
     * @param array<string, mixed> $redisContentStores
     * @param array<string, mixed> $configEpochSettings
     */
    public function __construct(
        private readonly PrunnerApiService $prunnerApiService,
        private readonly ContentReleaseManager $contentReleaseManager,
        private readonly BackendUiDataService $backendUiDataService,
        private readonly WorkerErrorLogAggregator $workerErrorLogAggregator,
        private readonly RedisClientManager $redisClientManager,
        private readonly RedisReleaseSwitchService $redisReleaseSwitchService,
        private readonly ContentReleaseCleaner $contentReleaseCleaner,
        private readonly RedisPruneService $redisPruneService,
        private readonly AutomaticReleaseSwitchService $automaticReleaseSwitchService,
        private readonly Translator $translator,
        private readonly BackendDateFormatter $backendDateFormatter,
        private readonly QuickPublishPreviewService $quickPublishPreviewService,
        #[Flow\InjectConfiguration('redisContentStores')]
        protected readonly array $redisContentStores,
        #[Flow\InjectConfiguration('configEpoch')]
        protected readonly array $configEpochSettings,
    ) {}

    public function indexAction(?string $contentStore = null): void
    {
        $contentStore = $contentStore
            ? RedisInstanceIdentifier::fromString($contentStore)
            : RedisInstanceIdentifier::primary();
        $redis = $this->redisClientManager->getRedis($contentStore);
        $storeSize = $redis->info('memory')['used_memory_human'];
        $currentConfigEpoch = $this->configEpochSettings['current'] ?? null;
        $previousConfigEpoch = $this->configEpochSettings['previous'] ?? null;
        $configEpochRedis = $redis->get('contentStore:configEpoch');
        $showToggleConfigEpochButton = $previousConfigEpoch !== null;

        $this->view->assign('contentStore', $contentStore->getIdentifier());
        $this->view->assign('overviewData', $this->backendUiDataService->loadBackendOverviewData($contentStore));
        $this->view->assign(
            'removedReleases',
            $this->backendUiDataService->loadRemovedReleasesOverviewData($contentStore),
        );
        $this->view->assign('redisContentStores', array_keys($this->redisContentStores));
        $this->view->assign('storeSize', $storeSize);
        $this->view->assign('toggleFromConfigEpoch', $configEpochRedis);
        $this->view->assign(
            'toggleToConfigEpoch',
            $configEpochRedis === $currentConfigEpoch ? $previousConfigEpoch : $currentConfigEpoch,
        );
        $this->view->assign('showToggleConfigEpochButton', $showToggleConfigEpochButton);
        $automaticReleasePauseState = $this->automaticReleaseSwitchService->getPauseState();
        $this->view->assign('automaticReleasePauseState', $automaticReleasePauseState);
        $this->view->assign(
            'automaticReleasePausedAt',
            $automaticReleasePauseState !== null
                ? $this->backendDateFormatter->format($automaticReleasePauseState->getPausedAt())
                : null,
        );
    }

    public function detailsAction(
        string $contentReleaseIdentifier,
        ?string $contentStore = null,
        ?string $detailTaskName = '',
        ?string $prunnerJobId = '',
        bool $showAllRenderingErrors = false,
    ): void {
        $contentReleaseIdentifier = ContentReleaseIdentifier::fromString($contentReleaseIdentifier);
        $contentStore = $contentStore
            ? RedisInstanceIdentifier::fromString($contentStore)
            : RedisInstanceIdentifier::primary();

        $this->view->assign('contentReleaseIdentifier', $contentReleaseIdentifier);
        $this->view->assign('contentStore', $contentStore->getIdentifier());

        $detailsData = $this->backendUiDataService->loadDetailsData($contentReleaseIdentifier, $contentStore);
        $this->view->assign('detailsData', $detailsData);
        $this->view->assign('redisContentStores', array_keys($this->redisContentStores));
        $this->view->assign('isPrimary', $contentStore->isPrimary());
        $this->view->assign(
            'manualSwitchEnabledStores',
            array_values(array_filter(
                array_keys($this->redisContentStores),
                fn(string $storeId): bool => $this->isManualSwitchEnabled(
                    RedisInstanceIdentifier::fromString($storeId),
                ),
            )),
        );

        // once the keys a removed release keeps have expired, its prunner job is all that is left of it
        $removedReleaseJob = null;
        if (is_string($prunnerJobId) && $prunnerJobId !== '' && $detailsData === null) {
            $removedReleaseJob = $this->prunnerApiService->loadJobDetail(
                PrunnerJobId::fromString($prunnerJobId)->toJobId(),
            );
        }
        $this->view->assign('removedReleaseJob', $removedReleaseJob);
        $job = $detailsData->job ?? $removedReleaseJob;

        if ($detailTaskName !== '') {
            $this->view->assign('detailTaskName', $detailTaskName);
            $this->view->assign('jobLogs', $this->prunnerApiService->loadJobLogs(
                $prunnerJobId ? PrunnerJobId::fromString($prunnerJobId)->toJobId() : $detailsData->job->getId(),
                $detailTaskName,
            ));
        } elseif ($showAllRenderingErrors && $job !== null) {
            $this->view->assign('workerErrorLogs', $this->workerErrorLogAggregator->aggregate($job));
        }
    }

    public function publishAllAction(): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $this->contentReleaseManager->cancelAllRunningContentReleases();
        $this->contentReleaseManager->startFullContentRelease();
        $this->redirect('index');
    }

    public function publishAllWithoutValidationAction(): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $this->contentReleaseManager->cancelAllRunningContentReleases();
        $this->contentReleaseManager->startFullContentRelease(false);
        $this->redirect('index');
    }

    public function removeAction(string $contentReleaseIdentifier, string $redisInstanceIdentifier): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $contentReleaseIdentifierToRemove = ContentReleaseIdentifier::fromString($contentReleaseIdentifier);
        $redisInstanceIdentifier = $redisInstanceIdentifier
            ? RedisInstanceIdentifier::fromString($redisInstanceIdentifier)
            : RedisInstanceIdentifier::primary();

        $bufferedOutput = new BufferedOutput();
        $logger = ContentReleaseLogger::fromSymfonyOutput($bufferedOutput, $contentReleaseIdentifierToRemove);

        // cancelling first keeps the render workers from re-creating the keys removed below
        if ($redisInstanceIdentifier->isPrimary()) {
            $this->contentReleaseManager->cancelRunningContentReleaseFor($contentReleaseIdentifierToRemove);
        }

        $removed = $this->contentReleaseCleaner->removeRelease(
            $contentReleaseIdentifierToRemove,
            $redisInstanceIdentifier,
            $logger,
        );
        if (!$removed) {
            $this->addFlashMessage($bufferedOutput->fetch(), '', Message::SEVERITY_ERROR);
        } else {
            $this->addFlashMessage('Release was removed.', '', Message::SEVERITY_OK);
        }

        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    public function switchAction(string $contentReleaseIdentifier, string $redisInstanceIdentifier): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $contentReleaseIdentifier = ContentReleaseIdentifier::fromString($contentReleaseIdentifier);
        $redisInstanceIdentifier = $redisInstanceIdentifier
            ? RedisInstanceIdentifier::fromString($redisInstanceIdentifier)
            : RedisInstanceIdentifier::primary();

        $this->refuseIfManualSwitchIsDisabled($redisInstanceIdentifier);

        $bufferedOutput = new BufferedOutput();
        $logger = ContentReleaseLogger::fromSymfonyOutput($bufferedOutput, $contentReleaseIdentifier);

        $switched = $this->redisReleaseSwitchService->switchContentRelease(
            $redisInstanceIdentifier,
            $contentReleaseIdentifier,
            $logger,
        );
        if ($switched) {
            $this->addManualSwitchNotice($redisInstanceIdentifier);
        } else {
            $this->addFlashMessage($bufferedOutput->fetch(), '', Message::SEVERITY_ERROR);
        }

        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    public function switchContentReleaseOnOtherInstanceAction(
        string $targetRedisInstanceIdentifier,
        string $contentReleaseIdentifier,
    ): ResponseInterface {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $targetRedisInstance = RedisInstanceIdentifier::fromString($targetRedisInstanceIdentifier);
        $this->refuseIfManualSwitchIsDisabled($targetRedisInstance);

        $redis = $this->redisClientManager->getPrimaryRedis();
        $currentContentReleaseId = $redis->get('contentStore:current');

        $this->prunnerApiService->schedulePipeline(PipelineName::create('manually_transfer_content_release'), [
            'contentReleaseId' => $contentReleaseIdentifier,
            'currentContentReleaseId' => $currentContentReleaseId ?: ContentReleaseManager::NO_PREVIOUS_RELEASE,
            'redisInstanceId' => $targetRedisInstanceIdentifier,
        ]);
        $this->addManualSwitchNotice($targetRedisInstance);

        $this->redirect('index', null, null, ['contentStore' => $targetRedisInstanceIdentifier]);
    }

    public function pruneContentStoreAction(string $redisInstanceIdentifier): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $redisInstanceIdentifier = RedisInstanceIdentifier::fromString($redisInstanceIdentifier);
        $this->redisPruneService->pruneRedisInstance($redisInstanceIdentifier);

        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    public function cancelRunningReleaseAction(string $redisInstanceIdentifier): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $redisInstanceIdentifier = RedisInstanceIdentifier::fromString($redisInstanceIdentifier);
        $this->contentReleaseManager->cancelAllRunningContentReleases();

        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    public function pauseAutomaticReleasesAction(?string $contentStore = null): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $this->automaticReleaseSwitchService->pause();
        $this->addFlashMessage($this->translateById('automaticReleases.paused.flashMessage'));

        $this->redirect('index', null, null, $contentStore !== null ? ['contentStore' => $contentStore] : []);
    }

    public function resumeAutomaticReleasesAction(?string $contentStore = null): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $this->automaticReleaseSwitchService->resume();
        $this->addFlashMessage($this->translateById('automaticReleases.resumed.flashMessage'));

        $this->redirect('index', null, null, $contentStore !== null ? ['contentStore' => $contentStore] : []);
    }

    public function toggleConfigEpochAction(string $redisInstanceIdentifier): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        $redisInstanceIdentifier = RedisInstanceIdentifier::fromString($redisInstanceIdentifier);
        $this->contentReleaseManager->toggleConfigEpoch($redisInstanceIdentifier);

        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    /**
     * Where the documents of a quick release are named. The index page offers it only while automatic releases are
     * paused, which is the situation a quick release exists for.
     */
    public function quickPublishFormAction(?string $contentStore = null, string $nodeIdentifiers = ''): void
    {
        $this->view->assign('contentStore', $contentStore);
        $this->view->assign('nodeIdentifiers', $nodeIdentifiers);
    }

    /**
     * What the given identifiers resolve to, before anything is published. The identifiers end up in a shell command
     * in the pipeline, so this is also where anything which is not a node identifier is rejected.
     */
    public function quickPublishPreviewAction(string $nodeIdentifiers, ?string $contentStore = null): ?ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        try {
            $identifiers = NodeIdentifiers::fromUserInput($nodeIdentifiers);
        } catch (Exception $exception) {
            $this->addFlashMessage($exception->getMessage(), '', Message::SEVERITY_ERROR);
            $this->redirect('quickPublishForm', null, null, [
                'contentStore' => $contentStore,
                'nodeIdentifiers' => $nodeIdentifiers,
            ]);
        }

        $previewRows = $this->quickPublishPreviewService->preview($identifiers, $this->controllerContext);

        $this->view->assign('contentStore', $contentStore);
        $this->view->assign('nodeIdentifiers', (string) $identifiers);
        $this->view->assign('previewRows', $previewRows);
        $this->view->assign('publishedRowCount', $this->quickPublishPreviewService->countPublishedRows($previewRows));

        return null;
    }

    public function quickPublishAction(string $nodeIdentifiers, ?string $contentStore = null): ResponseInterface
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return new Response(405, [], 'Method not allowed');
        }

        try {
            $contentReleaseIdentifier = $this->contentReleaseManager->startQuickContentRelease(NodeIdentifiers::fromUserInput(
                $nodeIdentifiers,
            ));
        } catch (Exception $exception) {
            // both the identifier check and the manager phrase their messages for the person reading this page
            $this->addFlashMessage($exception->getMessage(), '', Message::SEVERITY_ERROR);
            $this->redirect('quickPublishForm', null, null, [
                'contentStore' => $contentStore,
                'nodeIdentifiers' => $nodeIdentifiers,
            ]);
        }

        $this->addFlashMessage($this->translateById('quickPublish.scheduled.flashMessage', [$contentReleaseIdentifier->getIdentifier()]));
        $this->redirect('index', null, null, $contentStore !== null ? ['contentStore' => $contentStore] : []);
    }

    /**
     * Stores with `manualSwitchEnabled: false` are not switched or transferred to from this module.
     */
    private function refuseIfManualSwitchIsDisabled(RedisInstanceIdentifier $redisInstanceIdentifier): void
    {
        if ($this->isManualSwitchEnabled($redisInstanceIdentifier)) {
            return;
        }

        $this->addFlashMessage(
            $this->translateById('manualSwitch.disabled.flashMessage', [$redisInstanceIdentifier->getIdentifier()]),
            '',
            Message::SEVERITY_ERROR,
        );
        $this->redirect('index', null, null, ['contentStore' => $redisInstanceIdentifier->getIdentifier()]);
    }

    private function isManualSwitchEnabled(RedisInstanceIdentifier $redisInstanceIdentifier): bool
    {
        return (bool) ($this->storeSetting($redisInstanceIdentifier, 'manualSwitchEnabled') ?? true);
    }

    /**
     * Shows the `manualSwitchNotice` of the store, e.g. a follow-up step the consumers of that store need.
     */
    private function addManualSwitchNotice(RedisInstanceIdentifier $redisInstanceIdentifier): void
    {
        $notice = (string) $this->storeSetting($redisInstanceIdentifier, 'manualSwitchNotice');
        if ($notice !== '') {
            $this->addFlashMessage($notice, '', Message::SEVERITY_NOTICE);
        }
    }

    private function storeSetting(RedisInstanceIdentifier $redisInstanceIdentifier, string $key): mixed
    {
        return $this->redisContentStores[$redisInstanceIdentifier->getIdentifier()][$key] ?? null;
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function translateById(string $labelId, array $arguments = []): string
    {
        return (string) $this->translator->translateById(
            $labelId,
            $arguments,
            null,
            null,
            'Main',
            'Flowpack.DecoupledContentStore',
        );
    }
}
