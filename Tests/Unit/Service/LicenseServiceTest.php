<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\LicenseService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class LicenseServiceTest extends UnitTestCase
{
    private const LICENSES = '{"name":"root","dependencies":{"a/b":{"version":"1.0","license":["MIT"]},"c/d":{"version":"2.0","license":[]}}}';

    #[Test]
    public function licensesAreCombinedWithSafeFundingLinks(): void
    {
        $funding = '{"a":{"https://example.com/sponsor":["b","other"],"javascript:alert(1)":["b"]}}';

        self::assertSame(
            [
                'packages' => [
                    ['name' => 'a/b', 'version' => '1.0', 'licenses' => ['MIT'], 'funding' => ['https://example.com/sponsor']],
                    ['name' => 'c/d', 'version' => '2.0', 'licenses' => [], 'funding' => []],
                ],
                'hasFunding' => true,
            ],
            $this->createSubject(new CliResult(true, self::LICENSES, '', 0), new CliResult(true, $funding, '', 0))->getOverview()
        );
    }

    #[Test]
    public function licensesAreShownWithoutFundingLinks(): void
    {
        $overview = $this->createSubject(new CliResult(true, self::LICENSES, '', 0), new CliResult(false, '', 'No network', 1))->getOverview();

        self::assertCount(2, $overview['packages']);
        self::assertFalse($overview['hasFunding']);
    }

    #[Test]
    public function failedLicensesAreAnError(): void
    {
        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('Broken');

        $this->createSubject(new CliResult(false, '', 'Broken', 1), new CliResult(true, '[]', '', 0))->getOverview();
    }

    private function createSubject(CliResult $licenses, CliResult $funding): LicenseService
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('runComposer')->willReturnCallback(
            static fn(array $arguments): CliResult => $arguments[0] === 'licenses' ? $licenses : $funding
        );
        return new LicenseService($composerService);
    }
}
