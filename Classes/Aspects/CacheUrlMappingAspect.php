<?php

declare(strict_types=1);

namespace Flowpack\DecoupledContentStore\Aspects;

use Flowpack\DecoupledContentStore\Core\Infrastructure\ContentReleaseLogger;
use Flowpack\DecoupledContentStore\Exception;
use Flowpack\DecoupledContentStore\NodeRendering\Dto\DocumentNodeCacheKey;
use Flowpack\DecoupledContentStore\NodeRendering\Dto\DocumentNodeCacheValues;
use Flowpack\DecoupledContentStore\NodeRendering\Extensibility\NodeRenderingExtensionManager;
use Flowpack\DecoupledContentStore\NodeRendering\Render\DocumentRenderer;
use Flowpack\DecoupledContentStore\NodeRendering\Render\RenderExceptionExtractor;
use JsonException;
use Neos\Cache\Exception as CacheException;
use Neos\Cache\Exception\InvalidDataException;
use Neos\Cache\Frontend\StringFrontend;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Aop\JoinPointInterface;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Fusion\Core\Cache\CacheSegmentParser;
use Neos\Fusion\Core\Cache\ContentCache;
use Neos\Fusion\Core\Cache\RuntimeContentCache;
use Neos\Fusion\Core\Runtime;
use Neos\Fusion\Exception as FusionException;
use Neos\Utility\Exception\PropertyNotAccessibleException;
use Neos\Utility\ObjectAccess;
use RuntimeException;

/**
 * This aspect creates the root cache entry which maps the URL to the root cache identifier during rendering.
 *
 * NOTE: This aspect is NOT active during interactive page rendering; but only when a content release is built
 * through Batch Rendering (so when {@see DocumentRenderer} has invoked the rendering. This is to keep complexity lower
 * and code paths simpler: The system NEVER re-uses content cache entries created by editors while browsing the page; but
 * ONLY re-uses content cache entries created by previous Batch Renderings.
 */
#[Flow\Aspect]
#[Flow\Scope('singleton')]
final class CacheUrlMappingAspect
{
    /**
     * are we currently rendering the page from within a Content Release? {@see DocumentRenderer}
     */
    private bool $isActive = false;

    private ?int $renderTimestamp = null;

    private array $currentEvaluateContext = [];

    /**
     * The cache entry identifier only carries a string identifier of the node, so the node is taken from the Fusion
     * context of the segment instead.
     */
    private ?Node $currentNode = null;

    private ?ActionRequest $actionRequest = null;

    #[Flow\Inject]
    protected ObjectManagerInterface $objectManager;

    /**
     * Injected via Objects.yaml
     */
    protected StringFrontend $contentCacheFrontend;

    private ?ContentReleaseLogger $contentReleaseLogger = null;

    /**
     * Did the current document rendering lead to a "doc--..." mapping entry? {@see afterDocumentRendering()}
     */
    private bool $mappingWasWrittenForCurrentDocument = false;

    public function __construct(
        private readonly ContentCache $contentCache,
        private readonly NodeRenderingExtensionManager $nodeRenderingExtensionManager,
        #[Flow\InjectConfiguration('nodeRendering.urlExcludelistRegex')]
        protected readonly string|false|null $urlExcludelistRegex,
    ) {}

    #[Flow\Before('method(Neos\Fusion\Core\Cache\RuntimeContentCache->postProcess())')]
    public function getCurrentEvaluateAndControllerContext(JoinPointInterface $joinPoint): void
    {
        $this->currentEvaluateContext = $joinPoint->getMethodArgument('evaluateContext');
        /** @var RuntimeContentCache $runtimeContentCache */
        $runtimeContentCache = $joinPoint->getProxy();
        /** @var Runtime $runtime */
        $runtime = ObjectAccess::getProperty($runtimeContentCache, 'runtime', true);
        $contextNode = $runtime->getCurrentContext()['node'] ?? null;
        $this->currentNode = $contextNode instanceof Node ? $contextNode : null;
        $actionRequest = $runtime->fusionGlobals->get('request');
        $this->actionRequest = $actionRequest instanceof ActionRequest ? $actionRequest : null;
    }

    /**
     * @throws Exception
     * @throws JsonException
     * @throws CacheException
     * @throws InvalidDataException
     * @throws FusionException
     * @throws PropertyNotAccessibleException
     */
    #[Flow\After('method(Neos\Fusion\Core\Cache\ContentCache->processCacheSegments())')]
    public function storeRootCacheIdentifier(JoinPointInterface $joinPoint): void
    {
        if (!$this->isActive) {
            return;
        }
        if (
            !isset($this->currentEvaluateContext['cacheIdentifierValues']['node'])
            || $this->currentNode === null
            || $this->actionRequest === null
        ) {
            return;
        }
        $node = $this->currentNode;
        $actionRequest = $this->actionRequest;

        $url = $this->getCurrentUrl($actionRequest);

        $storeCacheEntries = $joinPoint->getMethodArgument('storeCacheEntries');
        // Do not create mapping (and check for consistency of root identifier) if storage of entries was disabled (e.g. exception was catched)
        if (!$storeCacheEntries) {
            $content = $joinPoint->getMethodArgument('content');
            $extractedExceptionDto = RenderExceptionExtractor::extractRenderingException($content);
            throw new Exception(
                'Cache was disabled for '
                . $url
                . ' with node '
                . NodeAddress::fromNode($node)->toJson()
                . ', but no exception was handled by the publishing. This could be caused by a missing publishing aware @exceptionHandler in Fusion.'
                . (
                    $extractedExceptionDto !== null ? "\nException extracted from output: {$extractedExceptionDto}" : ''
                ),
                1539156004,
            );
        }

        $content = $joinPoint->getMethodArgument('content');
        $randomCacheMarker = ObjectAccess::getProperty($this->contentCache, 'randomCacheMarker', true);

        /** @var CacheSegmentParser $parser */
        $parser = $this->objectManager->get(CacheSegmentParser::class, $content, $randomCacheMarker);
        // The last segment is (for now) always the root path (if it's cached)
        $segments = $parser->getCacheSegments();
        $lastSegment = end($segments);
        $rootIdentifier = $lastSegment['identifier'];
        $rootTags = explode(',', $lastSegment['metadata']);
        $rootTags = $this->sanitizeTags($rootTags);

        $logger = $this->contentReleaseLogger;
        if ($logger === null) {
            throw new RuntimeException('TODO Logger not found - should never happen');
        }
        if ($this->urlIsMatchingBlacklist($url)) {
            $logger->info(sprintf(
                'Skipping URL %s, because it matches the blacklist %s',
                $url,
                $this->urlExcludelistRegex,
            ));

            return;
        }

        if ($rootIdentifier === null) {
            throw new Exception(
                'Could not find root cache identifier for ' . $url . ', possible rendering error?',
                1491394849,
            );
        }

        $logger->debug('Mapping URL ' . $url . ' to ' . $rootIdentifier . ' with tags ' . implode(', ', $rootTags));

        $arguments = $this->getCurrentArguments($actionRequest);
        // TODO: To make parallel rendering possible, we need to make sure that the cache key also includes the currently rendered workspace, as the node might originate from a base workspace (usually live). See `DocumentNodeCacheKey`.
        $rootKey = DocumentNodeCacheKey::fromNodeAndArguments($node, $arguments);
        $rootCacheValues = DocumentNodeCacheValues::create($rootIdentifier, $url)->withMetadata(
            'renderTime',
            (int) (microtime(true) * 1000) - $this->renderTimestamp,
        );
        // allow other document metadata generators here
        $rootCacheValues = $this->nodeRenderingExtensionManager->runDocumentMetadataGenerators(
            $node,
            $arguments,
            $actionRequest,
            $rootCacheValues,
        );
        $this->contentCacheFrontend->set(
            $rootKey->redisKeyName(),
            json_encode($rootCacheValues, JSON_THROW_ON_ERROR),
            $rootTags,
        );
        $this->mappingWasWrittenForCurrentDocument = true;
    }

    private function getCurrentUrl(ActionRequest $actionRequest): string
    {
        $httpRequest = $actionRequest->getHttpRequest();
        $url = $httpRequest->getUri();
        $url = $url->withQuery('');

        return (string) $url;
    }

    private function getCurrentArguments(ActionRequest $actionRequest): array
    {
        $arguments = $actionRequest->getArguments();
        unset($arguments['node']);
        return $arguments;
    }

    private function sanitizeTags(array $tags): array
    {
        foreach ($tags as $key => $value) {
            $tags[$key] = strtr($value, '.:', '_-');
        }
        return $tags;
    }

    private function urlIsMatchingBlacklist(string $url): bool
    {
        if (!is_string($this->urlExcludelistRegex)) {
            // no blacklist configured; so we allow all URLs.
            return false;
        }
        return preg_match($this->urlExcludelistRegex, $url) === 1;
    }

    public function beforeDocumentRendering(ContentReleaseLogger $contentReleaseLogger): void
    {
        $this->isActive = true;
        $this->contentReleaseLogger = $contentReleaseLogger;
        $this->renderTimestamp = (int) (microtime(true) * 1000);
        $this->mappingWasWrittenForCurrentDocument = false;
    }

    public function afterDocumentRendering(): void
    {
        // Without a mapping entry, the NodeRenderOrchestrator can never see this document as rendered, and will
        // schedule it again in the next iteration. Most ways of getting here are silent (no exception, no rendering
        // error), so we make some noise - otherwise the content release just fails with the retry limit and no hint
        // about the reason. {@see storeRootCacheIdentifier()}
        if (!$this->mappingWasWrittenForCurrentDocument && $this->contentReleaseLogger !== null) {
            $this->contentReleaseLogger->warn(
                'No "doc--..." mapping entry was written for this rendering, so it can never be added to the content release. Either the rendering was fully served from the content cache (then the content cache entries of this node need to be flushed before re-rendering), or its URL is excluded via nodeRendering.urlExcludelistRegex while the node is still part of the enumeration.',
            );
        }

        $this->isActive = false;
        $this->contentReleaseLogger = null;
        $this->mappingWasWrittenForCurrentDocument = false;
    }
}
