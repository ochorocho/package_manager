<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\DiagnosisService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class DiagnosisServiceTest extends UnitTestCase
{
    #[Test]
    public function unmetRequirementsAreAResultDespiteTheExitCode(): void
    {
        $json = json_encode([
            ['name' => 'ext-curl', 'version' => '8.3', 'status' => 'success', 'failed_requirement' => null, 'provider' => null],
            ['name' => 'ext-nope', 'version' => 'n/a', 'status' => 'missing', 'failed_requirement' => ['source' => 'a/b', 'constraint' => '*']],
            ['name' => 'php', 'version' => '8.3.37', 'status' => 'failed', 'failed_requirement' => ['source' => 'c/d', 'constraint' => '^7']],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                ['name' => 'ext-nope', 'version' => 'n/a', 'isMissing' => true, 'constraint' => '*', 'source' => 'a/b'],
                ['name' => 'php', 'version' => '8.3.37', 'isMissing' => false, 'constraint' => '^7', 'source' => 'c/d'],
            ],
            $this->createSubject(new CliResult(false, $json, '', 2))->getUnmetPlatformRequirements()
        );
    }

    #[Test]
    public function metRequirementsAreToldApartFromAFailedCheck(): void
    {
        self::assertSame([], $this->createSubject(new CliResult(true, '[]', '', 0))->getUnmetPlatformRequirements());
        self::assertNull($this->createSubject(new CliResult(false, '', 'Broken', 1))->getUnmetPlatformRequirements());
    }

    #[Test]
    public function diagnosisIsParsedDespiteTheExitCode(): void
    {
        $output = <<<'OUT'
            Checking pubkeys: FAIL
            Missing pubkey for tags verification
            Missing pubkey for dev verification
            Checking Composer version: OK
            Composer version: 2.11.4
            PHP version: 8.3.37
            zip: extension present, unzip present, 7-Zip not available
            Checking composer.json: WARNING
            require.a/b : unbound version constraints (@dev) should be avoided
            Checking git settings: OK git version 2.47.3
            Checking https connectivity to packagist: WARNING
            Composer version: 2.11.4
            OUT;

        self::assertSame(
            [
                ['name' => 'pubkeys', 'status' => 'error', 'details' => "Missing pubkey for tags verification\nMissing pubkey for dev verification"],
                ['name' => 'Composer version', 'status' => 'ok', 'details' => ''],
                ['name' => 'composer.json', 'status' => 'warning', 'details' => 'require.a/b : unbound version constraints (@dev) should be avoided'],
                ['name' => 'git settings', 'status' => 'ok', 'details' => 'git version 2.47.3'],
                ['name' => 'https connectivity to packagist', 'status' => 'warning', 'details' => ''],
            ],
            $this->createSubject(new CliResult(false, $output, '', 2))->diagnose()['checks']
        );
    }

    #[Test]
    public function diagnosisWithoutChecksIsAFailure(): void
    {
        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('No PHP');

        $this->createSubject(new CliResult(false, '', 'No PHP', 1))->diagnose();
    }

    private function createSubject(CliResult $result): DiagnosisService
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('runComposer')->willReturn($result);

        return new DiagnosisService($composerService);
    }
}
