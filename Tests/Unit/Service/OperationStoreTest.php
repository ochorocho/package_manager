<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\OperationStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class OperationStoreTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Keeps away from an operation of the real installation.
        $varPath = Environment::getVarPath() . '/tests/operation-' . bin2hex(random_bytes(4));
        mkdir($varPath, 0777, true);
        $this->testFilesToDelete[] = $varPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            Environment::getProjectPath(),
            Environment::getPublicPath(),
            $varPath,
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }

    #[Test]
    public function operationIsRestoredWithItsResult(): void
    {
        $result = new OperationResult('update', ['a/b'], new ComposerResult(true, 'out', '', 0, true), null, null, 'out', ['a/b' => ['A.php']]);
        $operation = new Operation('id', 'update', ['a/b'], true, new OperationOptions(patchOnly: true), 1, 5, OperationState::Finished, $result);

        (new OperationStore())->save($operation);

        self::assertEquals($operation, (new OperationStore())->load());
    }

    /**
     * The output of Composer may contain addresses of private repositories.
     */
    #[Test]
    public function filesAreOnlyReadableByTheOwner(): void
    {
        $subject = new OperationStore();
        $subject->save(new Operation('id', 'update', [], true, new OperationOptions(), 1, 5));

        $folder = dirname($subject->createLogFile());
        self::assertSame(0600, fileperms($folder . '/operation') & 0777);
        self::assertSame(0600, fileperms($folder . '/log') & 0777);
        self::assertSame(['log', 'operation'], array_values(array_diff((array)scandir($folder), ['.', '..'])));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['no serialized data'])]
    #[TestWith(['O:11:"ArrayObject":0:{}'])]
    #[TestWith(['O:40:"Ochorocho\PackageManager\Dto\Operation":0:{}'])]
    public function unusableFileIsNoOperation(string $content): void
    {
        $subject = new OperationStore();
        self::assertNull($subject->load());
        file_put_contents(dirname($subject->createLogFile()) . '/operation', $content);

        self::assertNull($subject->load());
    }

    #[Test]
    public function logIsEmptyUntilThereIsOutput(): void
    {
        $subject = new OperationStore();
        self::assertSame('', $subject->getLog());

        file_put_contents($subject->createLogFile(), "Error\n");
        self::assertSame('Error', $subject->getLog());
    }
}
