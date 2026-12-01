<?php

declare(strict_types=1);

namespace Flowpack\DecoupledContentStore\NodeRendering\Infrastructure;

use Flowpack\DecoupledContentStore\NodeRendering\Dto\DocumentNodeCacheKey;
use Flowpack\DecoupledContentStore\NodeRendering\Dto\DocumentNodeCacheValues;
use Flowpack\DecoupledContentStore\NodeRendering\Dto\RenderedDocumentFromContentCache;
use Neos\Cache\Backend\AbstractBackend;
use Neos\Cache\Backend\RedisBackend;
use Neos\Cache\Frontend\StringFrontend;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Package\Exception\UnknownPackageException;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Security\Cryptography\HashService;
use Neos\Fusion\Core\Cache\ContentCache;

/**
 * @Flow\Scope("singleton")
 */
class RedisContentCacheReader
{
    /**
     * @Flow\Inject
     * @var StringFrontend
     */
    protected $contentCache;

    /**
     * @Flow\Inject
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @Flow\InjectConfiguration(path="cache.applicationIdentifier", package="Neos.Flow")
     * @var string
     */
    protected $applicationIdentifier;

    #[Flow\Inject]
    protected HashService $hashService;

    protected ?string $scriptSha1 = null;
    protected ?\Redis $redis = null;

    public function tryToExtractRenderingForEnumeratedNodeFromContentCache(DocumentNodeCacheKey $documentNodeCacheKey): RenderedDocumentFromContentCache
    {
        /**
         * @see AbstractBackend::setCache()
         */
        $identifierPrefix = md5($this->applicationIdentifier) . ':';

        $redis = $this->getRedis();

        $serializedCacheValues = $redis->get($documentNodeCacheKey->fullyQualifiedRedisKeyName($identifierPrefix));
        if ($serializedCacheValues === false) {
            return RenderedDocumentFromContentCache::createIncomplete(
                'No Redis Key "' . $documentNodeCacheKey->redisKeyName() . '" found.',
            );
        }
        $documentNodeCacheValues = DocumentNodeCacheValues::fromJsonString($serializedCacheValues);
        $res = $this->executeRedisCall([
            $documentNodeCacheValues->getRootIdentifier(),
            $identifierPrefix,
            $this->contentCacheSignsPlaceholders() ? '1' : '0',
        ]);
        [$content, $error, $placeholderIdentifiers, $placeholderSignatures] = $res;

        if (strlen($error) > 0) {
            return RenderedDocumentFromContentCache::createIncomplete($error);
        }
        $signatureError = $this->findInvalidPlaceholderSignature($placeholderIdentifiers, $placeholderSignatures);
        if ($signatureError !== null) {
            return RenderedDocumentFromContentCache::createIncomplete($signatureError);
        }
        return RenderedDocumentFromContentCache::createWithFullContent($content, $documentNodeCacheValues);
    }

    /**
     * Neos.Fusion signs its placeholders since the security releases 8.3.37 / 8.4.10 (GHSA-mrg2-7mrr-4qqm). Older
     * versions write them unsigned, so the 40 hex characters after a placeholder are content there, not a signature.
     * Whether a signature is required must come from the installed code and not from the cached data: an unsigned
     * placeholder looks exactly like a forged one.
     */
    private function contentCacheSignsPlaceholders(): bool
    {
        return str_contains(ContentCache::CACHE_PLACEHOLDER_REGEX, '?P<signature>');
    }

    /**
     * Like ContentCache::replaceCachePlaceholders(), only placeholders signed by the content cache may be resolved;
     * an invalid signature counts as a cache miss, so the document is rendered again. The Lua script resolves the
     * placeholders before this check, because Redis has no access to the HMAC key; its result is only used if every
     * signature is valid.
     *
     * @param list<string> $identifiers
     * @param list<string> $signatures signature of the placeholder of the identifier at the same index
     */
    private function findInvalidPlaceholderSignature(array $identifiers, array $signatures): ?string
    {
        foreach ($identifiers as $index => $identifier) {
            $placeholder = ContentCache::CACHE_SEGMENT_START_TOKEN . ContentCache::CACHE_SEGMENT_MARKER . $identifier
                . ContentCache::CACHE_SEGMENT_END_TOKEN . ContentCache::CACHE_SEGMENT_MARKER;
            if (!$this->hashService->validateHmac($placeholder, $signatures[$index] ?? '')) {
                return 'Content cache placeholder ' . $identifier . ' has an invalid signature';
            }
        }
        return null;
    }

    protected function executeRedisCall(array $params): array
    {
        $redis = $this->getRedis();

        $this->prepareRedisScript();
        try {
            // starting with Lua 7, eval_ro can be used.
            $res = $redis->evalSha($this->scriptSha1, $params);

            $error = $redis->getLastError();
            if ($error !== null) {
                throw new \RuntimeException('Redis error: ' . $error);
            }
        } catch (\Exception $e) {
            throw new \RuntimeException('Redis script execution error: ' . $e->getMessage());
        }

        if (!is_array($res) || count($res) !== 4) {
            throw new \RuntimeException('Result is no array of length 4, but: ' . count($res));
        }

        return $res;
    }

    protected function prepareRedisScript(): void
    {
        $redis = $this->getRedis();

        try {
            // Load script into redis if it is not already loaded
            $scriptExists = false;
            if ($this->scriptSha1) {
                $scriptExists = $redis->script('exists', $this->scriptSha1)[0] ?? false;
            }
            if (!$scriptExists) {
                $script = $this->buildRedisScript();
                $this->scriptSha1 = $redis->script('load', $script);
            }
        } catch (\RedisException $e) {
            throw new \RuntimeException('Redis Error: ' . $e->getMessage());
        }
    }

    protected function buildRedisScript(): string
    {
        $maxNestLevel = ContentCache::MAXIMUM_NESTING_LEVEL;
        $contentCacheStartToken = ContentCache::CACHE_SEGMENT_START_TOKEN;
        $contentCacheEndToken = ContentCache::CACHE_SEGMENT_END_TOKEN;
        $contentCacheMarker = ContentCache::CACHE_SEGMENT_MARKER;

        return <<<LUA
                local rootIdentifier = ARGV[1]
                local identifierPrefix = ARGV[2]
                local requireSignature = ARGV[3] == '1'

                local placeholderPattern = '{$contentCacheStartToken}{$contentCacheMarker}([a-f0-9]+){$contentCacheEndToken}{$contentCacheMarker}'
                local signaturePattern = '^' .. string.rep('[a-f0-9]', 40)

                -- every distinct placeholder signature, verified by the caller (Redis has no access to the HMAC key)
                local placeholderIdentifiers = {}
                local placeholderSignatures = {}
                local seenPlaceholders = {}

                local function readContentCacheRecursively(identifier, depth)
                    depth = depth or 1

                    if depth > ${maxNestLevel} then
                        -- Return an error in this case
                        return '', 'Maximum Nesting Level Reached'
                    end

                    local content = redis.call('GET', identifierPrefix .. 'Neos_Fusion_Content:entry:' .. identifier)
                    if not content then
                        return '', identifierPrefix .. 'Neos_Fusion_Content:entry:' .. identifier .. ' not found'
                    end

                    -- Like ContentCache::replaceCachePlaceholders(), a placeholder without signature counts as a cache
                    -- miss, so the document is rendered again (only if the installed Neos.Fusion signs placeholders).
                    local parts = {}
                    local position = 1
                    while true do
                        local placeholderStart, placeholderEnd, id = string.find(content, placeholderPattern, position)
                        if not placeholderStart then
                            break
                        end

                        local nextPosition = placeholderEnd + 1
                        if requireSignature then
                            local signature = string.match(content, signaturePattern, placeholderEnd + 1)
                            if not signature then
                                return nil, 'Content cache placeholder ' .. id .. ' in entry ' .. identifier .. ' is not signed'
                            end
                            if not seenPlaceholders[id .. signature] then
                                seenPlaceholders[id .. signature] = true
                                placeholderIdentifiers[#placeholderIdentifiers + 1] = id
                                placeholderSignatures[#placeholderSignatures + 1] = signature
                            end
                            nextPosition = placeholderEnd + 41
                        end

                        local nestedContent, errMsg = readContentCacheRecursively(id, depth + 1)
                        if errMsg then
                            return nil, errMsg
                        end

                        parts[#parts + 1] = string.sub(content, position, placeholderStart - 1)
                        parts[#parts + 1] = nestedContent
                        position = nextPosition
                    end
                    parts[#parts + 1] = string.sub(content, position)

                    return table.concat(parts), nil
                end

                local content, error = readContentCacheRecursively(rootIdentifier)
                if not error then
                    error = ''
                end

                if not content then
                    content = ''
                end

                return {content, error, placeholderIdentifiers, placeholderSignatures}
            LUA;
    }

    /**
     * @throws UnknownPackageException
     */
    protected function getRedis(): \Redis
    {
        if ($this->redis) {
            return $this->redis;
        }

        $packageManager = $this->objectManager->get(PackageManager::class);
        $flowPackage = $packageManager->getPackage('Neos.Flow');
        preg_match('/^(\d+\.\d+)/', $flowPackage->getInstalledVersion(), $versionMatches);
        $flowMajorVersion = (int) ($versionMatches[1] ?? '0');

        $backend = $this->contentCache->getBackend();

        if ($flowMajorVersion >= 8 && $backend instanceof RedisBackend) {
            $reflProp = new \ReflectionProperty(RedisBackend::class, 'redis');
            $reflProp->setAccessible(true);
            $this->redis = $reflProp->getValue($backend);
            return $this->redis;
        }

        if (get_class($backend) === 'Sandstorm\OptimizedRedisCacheBackend\OptimizedRedisCacheBackend') {
            $reflProp = new \ReflectionProperty(
                \Sandstorm\OptimizedRedisCacheBackend\OptimizedRedisCacheBackend::class,
                'redis',
            );
            $reflProp->setAccessible(true);
            $this->redis = $reflProp->getValue($backend);
            return $this->redis;
        }

        throw new \RuntimeException(
            'The cache backend for "Neos_Fusion_Content" must be an OptimizedRedisCacheBackend, but is '
                . get_class($backend),
            1622570000,
        );
    }
}
