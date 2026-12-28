<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\RepositoryDirectoryCheck;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RepositoryDirectoryCheckTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    #[Before]
    protected function createProject(): void
    {
        $directory = Environment::getVarPath() . '/tests/' . uniqid('directories-');
        $this->testFilesToDelete[] = $directory;
        foreach (['outside', 'project/empty', 'project/packages/theme', 'project/artifacts/vendor'] as $path) {
            mkdir($directory . '/' . $path, 0777, true);
        }
        touch($directory . '/project/packages/theme/composer.json');
        touch($directory . '/project/artifacts/vendor/theme-1.0.0.zip');
        touch($directory . '/project/file.zip');
        symlink($directory . '/outside', $directory . '/project/link-outside');
        symlink($directory . '/project/packages', $directory . '/project/link-inside');
        // Deployments often use a symlink for the project itself.
        symlink($directory . '/project', $directory . '/current');
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $directory . '/current',
            $directory . '/current/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }

    #[Test]
    #[TestWith(['path', 'packages/theme'])]
    #[TestWith(['path', 'packages/*'])]
    #[TestWith(['path', 'packages/'])]
    #[TestWith(['path', '*'])]
    #[TestWith(['path', 'empty/*'])]
    #[TestWith(['path', 'link-inside/*'])]
    #[TestWith(['artifact', 'artifacts'])]
    #[TestWith(['artifact', 'link-inside'])]
    #[TestWith(['vcs', 'https://example.com/missing.git'])]
    public function usableDirectoryIsAccepted(string $type, string $path): void
    {
        self::assertNull($this->createSubject()->findProblem($type, $path));
    }

    #[Test]
    #[TestWith(['path', 'missing', '"missing" was not found'])]
    #[TestWith(['path', 'missing/*', '"missing" was not found'])]
    #[TestWith(['path', 'packages/missing/*/sub', '"packages/missing" was not found'])]
    #[TestWith(['path', 'file.zip', '"file.zip" is a file'])]
    #[TestWith(['path', 'link-outside/*', '"link-outside" leads out of the project'])]
    #[TestWith(['artifact', 'missing', '"missing" was not found'])]
    #[TestWith(['artifact', 'file.zip', '"file.zip" is a file'])]
    #[TestWith(['artifact', 'artifacts/*', 'without wildcards'])]
    #[TestWith(['artifact', 'link-outside', '"link-outside" leads out of the project'])]
    public function problemIsNamed(string $type, string $path, string $message): void
    {
        self::assertStringContainsString($message, (string)$this->createSubject()->findProblem($type, $path));
    }

    #[Test]
    #[TestWith(['path', 'packages/*', false])]
    #[TestWith(['path', 'packages/{theme,other}', false])]
    #[TestWith(['path', 'packages/theme/', false])]
    #[TestWith(['path', 'packages', true])]
    #[TestWith(['path', 'empty/*', true])]
    #[TestWith(['artifact', 'artifacts', false])]
    #[TestWith(['artifact', 'empty', true])]
    #[TestWith(['vcs', 'https://example.com/a.git', false])]
    public function directoryWithoutPackageIsNoticed(string $type, string $path, bool $expected): void
    {
        self::assertSame($expected, $this->createSubject()->isEmpty($type, $path));
    }

    private function createSubject(): RepositoryDirectoryCheck
    {
        return new RepositoryDirectoryCheck(new EnglishLabels());
    }
}
