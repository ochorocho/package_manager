<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Search;

use Ochorocho\PackageManager\Search\PathRepoSearchProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PathRepoSearchProviderTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['packages/*', ['vendor/news-list', 'vendor/news']])]
    #[TestWith(['packages/news/', ['vendor/news']])]
    #[TestWith(['missing', []])]
    public function packagesOfTheFoldersAreFound(string $url, array $expected): void
    {
        $projectPath = Environment::getVarPath() . '/tests/path-' . bin2hex(random_bytes(4));
        $this->testFilesToDelete[] = $projectPath;
        $files = ['news' => '{"name":"vendor/news"}', 'news-list' => '{"name":"vendor/news-list"}', 'other' => '{"name":"vendor/other"}', 'broken' => '{news', 'unnamed' => '{"description":"news"}'];
        foreach ($files as $folder => $content) {
            mkdir($projectPath . '/packages/' . $folder, 0777, true);
            file_put_contents($projectPath . '/packages/' . $folder . '/composer.json', $content);
        }
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturn(false);

        $packages = (new PathRepoSearchProvider('test', $url, $projectPath, $cache))->search('news');

        self::assertSame($expected, array_column($packages, 'name'));
    }
}
