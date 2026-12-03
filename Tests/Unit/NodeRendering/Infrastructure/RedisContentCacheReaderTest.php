<?php

declare(strict_types=1);

namespace Flowpack\DecoupledContentStore\Tests\Unit\NodeRendering\Infrastructure;

use Flowpack\DecoupledContentStore\NodeRendering\Infrastructure\RedisContentCacheReader;
use Neos\Cache\Frontend\StringFrontend;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Security\Cryptography\HashService;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Fusion\Core\Cache\CacheSegmentParser;
use Neos\Fusion\Core\Cache\ContentCache;

/**
 * The reader rebuilds the placeholder string to check its signature, so it has to match byte for byte what
 * CacheSegmentParser signs when it stores an entry.
 */
final class RedisContentCacheReaderTest extends UnitTestCase
{
    private const RANDOM_MARKER = 'abcdefghijklm';

    private HashService $hashService;
    private RedisContentCacheReader $reader;

    protected function setUp(): void
    {
        $cache = $this->createMock(StringFrontend::class);
        $cache->method('get')->with('encryptionKey')->willReturn(bin2hex(random_bytes(48)));
        $this->hashService = new HashService();
        (new \ReflectionProperty(HashService::class, 'cache'))->setValue($this->hashService, $cache);

        $this->reader = new RedisContentCacheReader(
            $this->hashService,
            self::createStub(PackageManager::class),
            'Flow',
        );
    }

    public function testDetectsThatTheInstalledContentCacheSignsPlaceholders(): void
    {
        // the stored entry carries a signature, so the feature check must say so as well
        $this->placeholderStoredByTheContentCache();

        self::assertTrue((new \ReflectionMethod($this->reader, 'contentCacheSignsPlaceholders'))->invoke($this->reader));
    }

    public function testSignatureWrittenByTheContentCacheIsValid(): void
    {
        [$identifier, $signature] = $this->placeholderStoredByTheContentCache();

        self::assertNull($this->findInvalidPlaceholderSignature([$identifier], [$signature]));
    }

    public function testTamperedSignatureIsInvalid(): void
    {
        [$identifier, $signature] = $this->placeholderStoredByTheContentCache();
        $tampered = ($signature[0] === '0' ? '1' : '0') . substr($signature, 1);

        self::assertStringContainsString(
            'invalid signature',
            (string) $this->findInvalidPlaceholderSignature([$identifier], [$tampered]),
        );
    }

    public function testSignatureOfAnotherPlaceholderIsInvalid(): void
    {
        [, $signature] = $this->placeholderStoredByTheContentCache();

        self::assertStringContainsString(
            'invalid signature',
            (string) $this->findInvalidPlaceholderSignature([md5('other')], [$signature]),
        );
    }

    /**
     * @return array{string, string} identifier and signature of the placeholder for a nested cached segment
     */
    private function placeholderStoredByTheContentCache(): array
    {
        $segment = static fn (string $identifier, string $content): string => ContentCache::CACHE_SEGMENT_START_TOKEN
            . self::RANDOM_MARKER . $identifier
            . ContentCache::CACHE_SEGMENT_SEPARATOR_TOKEN . self::RANDOM_MARKER . 'Everything'
            . ContentCache::CACHE_SEGMENT_SEPARATOR_TOKEN . self::RANDOM_MARKER . $content
            . ContentCache::CACHE_SEGMENT_END_TOKEN . self::RANDOM_MARKER;

        $outer = md5('outer');
        $parser = new CacheSegmentParser(
            $segment($outer, '<div>' . $segment(md5('inner'), 'inner') . '</div>'),
            self::RANDOM_MARKER,
            $this->hashService,
        );
        $storedOuterEntry = $parser->getCacheSegments()[$outer]['content'];

        $match = [];
        self::assertSame(1, preg_match(ContentCache::CACHE_PLACEHOLDER_REGEX, $storedOuterEntry, $match));
        self::assertArrayHasKey('signature', $match);
        return [$match['identifier'], $match['signature']];
    }

    /**
     * @param list<string> $identifiers
     * @param list<string> $signatures
     */
    private function findInvalidPlaceholderSignature(array $identifiers, array $signatures): ?string
    {
        return (new \ReflectionMethod($this->reader, 'findInvalidPlaceholderSignature'))
            ->invoke($this->reader, $identifiers, $signatures);
    }
}
