<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\PhpBinary;
use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerRunner;
use Ochorocho\PackageManager\Service\DiagnosisService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class DiagnosisServiceTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;
    protected bool $resetSingletonInstances = true;

    private const REQUIREMENTS = '[{"name":"php","version":"8.3.37","status":"success"}]';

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
            $this->check(['requirements' => new CliResult(false, $json, '', 2)])['unmetRequirements']
        );
    }

    #[Test]
    public function metRequirementsAreToldApartFromAFailedCheck(): void
    {
        self::assertSame([], $this->check([])['unmetRequirements']);
        self::assertNull($this->check(['requirements' => new CliResult(false, '', 'Broken', 1)])['unmetRequirements']);
    }

    #[Test]
    #[TestWith(['Composer version 2.11.4 2026-11-02 15:26:28', '2.11.4', '2026-11-02'])]
    #[TestWith(['Composer version 2.9-dev+abc (2.9-dev) 2025-10-01 10:00:00', '2.9-dev+abc', '2025-10-01'])]
    #[TestWith(['Composer version 2.11.4', '2.11.4', ''])]
    #[TestWith(['Broken', '', ''])]
    public function versionAndReleaseDateAreParsed(string $output, string $version, string $releasedAt): void
    {
        $checks = $this->check(['version' => new CliResult(true, $output, '', 0)]);

        self::assertSame([$version, $releasedAt], [$checks['version'], $checks['releasedAt']]);
    }

    #[Test]
    public function checksAreCachedUntilTheLockFileChanges(): void
    {
        $projectPath = $this->createProject(['composer.lock' => '{}']);
        $composer = $this->createMock(ComposerRunner::class);
        $composer->expects(self::exactly(2))->method('runAll')->willReturn($this->createResults([]));
        $subject = $this->createSubject($composer);

        $checks = $subject->getComposerChecks();
        self::assertSame($checks, $subject->getComposerChecks());
        file_put_contents($projectPath . '/composer.lock', '{"packages":[]}');
        clearstatcache();
        $subject->getComposerChecks();
    }

    #[Test]
    public function failedChecksAreNotCached(): void
    {
        $composer = $this->createMock(ComposerRunner::class);
        $composer->expects(self::exactly(2))->method('runAll')
            ->willReturn($this->createResults(['requirements' => new CliResult(false, '', 'Broken', 1)]));
        $subject = $this->createSubject($composer);

        $subject->getComposerChecks();
        $subject->getComposerChecks();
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
            Checking composer.json: %ESC%[30;43mWARNING%ESC%[39;49m
            %ESC%[30;43mrequire.a/b : unbound version constraints (@dev) should be avoided%ESC%[39;49m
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
            $this->createSubjectWithResult(new CliResult(false, str_replace('%ESC%', "\e", $output), '', 2))->diagnose()['checks']
        );
    }

    #[Test]
    public function diagnosisWithoutChecksIsAFailure(): void
    {
        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('No PHP');

        $this->createSubjectWithResult(new CliResult(false, '', 'No PHP', 1))->diagnose();
    }

    #[Test]
    #[TestWith([0, '', true])]
    #[TestWith([2, 'name : The property name is required', true])]
    #[TestWith([2, "# Lock file errors\n- The lock file is not up to date with the latest changes in composer.json", false])]
    #[TestWith([1, 'The command was stopped after 120 seconds.', false])]
    public function onlyLockFileProblemsMakeTheLockFileOutdated(int $exitCode, string $errorOutput, bool $expected): void
    {
        $checks = $this->check(['lock' => new CliResult($exitCode === 0, '', $errorOutput, $exitCode)]);

        self::assertSame($expected, $checks['lockFresh']);
    }

    #[Test]
    public function platformPackagesAreListed(): void
    {
        $json = '{"platform":[{"name":"php","version":"8.3.37"},{"name":"ext-curl","version":"8.3.37"}]}';

        self::assertSame(
            ['php' => '8.3.37', 'ext-curl' => '8.3.37'],
            $this->check(['platform' => new CliResult(true, $json, '', 0)])['platform']
        );
        self::assertSame([], $this->check(['platform' => new CliResult(false, '', 'Broken', 1)])['platform']);
    }

    /**
     * @param array<string, string> $files Path => content
     */
    private function createProject(array $files): string
    {
        $projectPath = Environment::getVarPath() . '/tests/project-' . bin2hex(random_bytes(4));
        $this->testFilesToDelete[] = $projectPath;
        foreach ($files as $path => $content) {
            $folder = dirname($projectPath . '/' . $path);
            if (!is_dir($folder)) {
                mkdir($folder, 0777, true);
            }
            file_put_contents($projectPath . '/' . $path, $content);
        }
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $projectPath,
            $projectPath . '/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );

        return $projectPath;
    }

    /**
     * @param array<string, CliResult> $results
     * @return array<string, CliResult>
     */
    private function createResults(array $results): array
    {
        return $results + [
            'version' => new CliResult(true, 'Composer version 2.11.4 2026-11-02 15:26:28', '', 0),
            'lock' => new CliResult(true, '', '', 0),
            'platform' => new CliResult(true, '{"platform":[{"name":"php","version":"8.3.37"}]}', '', 0),
            'requirements' => new CliResult(true, self::REQUIREMENTS, '', 0),
        ];
    }

    /**
     * @param array<string, CliResult> $results Differences to the results without problems
     * @return array<string, mixed>
     */
    private function check(array $results): array
    {
        $composer = self::createStub(ComposerRunner::class);
        $composer->method('runAll')->willReturn($this->createResults($results));

        return $this->createSubject($composer)->getComposerChecks();
    }

    private function createSubjectWithResult(CliResult $result): DiagnosisService
    {
        $composer = self::createStub(ComposerRunner::class);
        $composer->method('run')->willReturn($result);

        return $this->createSubject($composer);
    }

    private function createSubject(ComposerRunner $composer): DiagnosisService
    {
        $phpBinaryProvider = self::createStub(PhpBinaryProvider::class);
        $phpBinaryProvider->method('get')->willReturn(new PhpBinary('/usr/bin/php', '8.3.37'));

        return new DiagnosisService(
            new VariableFrontend('test', new TransientMemoryBackend()),
            $composer,
            self::createStub(ComposerBinaryProvider::class),
            $phpBinaryProvider,
        );
    }
}
