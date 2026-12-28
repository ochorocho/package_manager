<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\ComposerRunner;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageInformationServiceTest extends UnitTestCase
{
    #[Test]
    public function failedUpdateCheckIsReportedAndNotCached(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::never())->method('set');

        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('No network');

        $this->createSubject(new CliResult(false, '', 'No network', 1), $cache)->getOutdatedPackagesCached();
    }

    #[Test]
    public function outdatedPackagesAreCached(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::once())->method('set');
        $json = '{"installed":[{"name":"a/b","version":"1.0","latest":"1.1","latest-status":"semver-safe-update"}]}';

        self::assertSame(
            ['a/b' => ['current' => '1.0', 'latest' => '1.1', 'latestStatus' => 'semver-safe-update', 'installable' => null]],
            $this->createSubject(new CliResult(true, $json, '', 0), $cache)->getOutdatedPackagesCached()
        );
    }

    /**
     * The latest version may not fit the constraints of the project.
     */
    #[Test]
    public function installableVersionComesFromAPreview(): void
    {
        $json = json_encode(['installed' => [
            ['name' => 'a/major', 'version' => '1.0', 'latest' => '2.0', 'latest-status' => 'update-possible'],
            ['name' => 'a/blocked', 'version' => '1.0', 'latest' => '2.0', 'latest-status' => 'update-possible'],
        ]], JSON_THROW_ON_ERROR);
        $preview = "  - Upgrading a/major (1.0 => 1.4)\n  - Upgrading a/other (1.0 => 1.1)\n  - Downgrading a/blocked (1.0 => 0.9)\n";
        $runner = self::createStub(CliRunner::class);
        $runner->method('run')->willReturnCallback(
            static fn(string $binary, array $arguments): CliResult => $arguments[0] === 'outdated'
                ? new CliResult(true, $json, '', 0)
                : new CliResult(in_array('--dry-run', $arguments, true), '', $preview, 0)
        );

        self::assertSame(
            ['a/major' => '1.4', 'a/blocked' => null],
            array_map(static fn(array $package): ?string => $package['installable'], $this->createSubjectForRunner($runner)->getOutdatedPackages())
        );
    }

    #[Test]
    public function failedPreviewIsLoggedAndKeepsTheOutdatedPackages(): void
    {
        $runner = self::createStub(CliRunner::class);
        $runner->method('run')->willReturnOnConsecutiveCalls(
            new CliResult(true, '{"installed":[{"name":"a/b","version":"1.0","latest":"1.1"}]}', '', 0),
            new CliResult(false, '', 'Conflict', 2)
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertNull($this->createSubjectForRunner($runner, null, $logger)->getOutdatedPackages()['a/b']['installable']);
    }

    #[Test]
    public function packagesWithoutMatchingVersionAreNotOutdated(): void
    {
        $json = '{"installed":[{"name":"a/b","version":"dev-main","latest":"[none matched]","latest-status":"update-possible"}]}';

        self::assertSame([], $this->createSubject(new CliResult(true, $json, '', 0))->getOutdatedPackages());
    }

    /**
     * Exit codes of the audit: 1 for advisories, 2 for abandoned packages, 3 for both.
     */
    #[Test]
    public function auditFindingsAreNoFailure(): void
    {
        $json = json_encode([
            'advisories' => ['a/b' => [['title' => 'XSS', 'cve' => null, 'severity' => 'high', 'affectedVersions' => '<2', 'link' => 'javascript:alert(1)']]],
            'abandoned' => ['c/d' => 'e/f', 'g/h' => null],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                'advisories' => [['package' => 'a/b', 'title' => 'XSS', 'cve' => '', 'severity' => 'high', 'affectedVersions' => '<2', 'link' => '']],
                'abandoned' => ['c/d' => 'e/f', 'g/h' => ''],
            ],
            $this->createSubject(new CliResult(false, $json, '', 3))->getAudit()
        );
    }

    #[Test]
    public function linksOfAPackageAreWebAddresses(): void
    {
        $json = '{"name":"a/b","homepage":"javascript:alert(1)","support":{"source":"javascript:alert(2)","issues":"https://example.com/issues"}}';

        self::assertSame(
            ['name' => 'a/b', 'homepage' => '', 'support' => ['source' => '', 'issues' => 'https://example.com/issues']],
            $this->createSubject(new CliResult(true, $json, '', 0))->getPackageInfo('a/b')
        );
    }

    #[Test]
    public function auditWithoutResultIsAFailure(): void
    {
        $this->expectException(ComposerCommandFailedException::class);

        $this->createSubject(new CliResult(false, '', 'No network', 100))->getAudit();
    }

    #[Test]
    public function failedDependencyTreeIsNotEmptyTree(): void
    {
        $this->expectException(ComposerCommandFailedException::class);

        $this->createSubject(new CliResult(false, '', 'Broken', 1))->getDependencyTree();
    }

    private function createSubject(CliResult $result, ?FrontendInterface $cache = null): PackageInformationService
    {
        $runner = self::createStub(CliRunner::class);
        $runner->method('run')->willReturn($result);

        return $this->createSubjectForRunner($runner, $cache);
    }

    private function createSubjectForRunner(CliRunner $cliRunner, ?FrontendInterface $cache = null, LoggerInterface $logger = new NullLogger()): PackageInformationService
    {
        $composer = new ComposerRunner($cliRunner, self::createStub(ComposerBinaryProvider::class));

        return new PackageInformationService(
            $cache ?? self::createStub(FrontendInterface::class),
            $composer,
            new ComposerService($composer),
            new ComposerOutputParser(new EnglishLabels()),
            $logger
        );
    }
}
