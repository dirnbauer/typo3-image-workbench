<?php

declare(strict_types=1);

namespace Webconsulting\ImageWorkbench\Tests\Unit\Controller;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ProcessedFileRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use Webconsulting\ImageWorkbench\Controller\SaveController;
use Webconsulting\ImageWorkbench\Service\EditableImageFinder;
use Webconsulting\ImageWorkbench\Service\ImageFormatConverter;
use Webconsulting\ImageWorkbench\Service\ImagePersistenceService;
use Webconsulting\ImageWorkbench\Service\SavedFileDescriber;

final class SaveControllerTest extends TestCase
{
    private mixed $previousBackendUser = null;
    private mixed $previousLang = null;

    protected function setUp(): void
    {
        $this->previousBackendUser = $GLOBALS['BE_USER'] ?? null;
        $this->previousLang = $GLOBALS['LANG'] ?? null;

        $backendUser = self::createStub(BackendUserAuthentication::class);
        $backendUser->method('getTSConfig')->willReturn([]);
        $GLOBALS['BE_USER'] = $backendUser;
        $GLOBALS['LANG'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBackendUser;
        $GLOBALS['LANG'] = $this->previousLang;
    }

    #[Test]
    public function rejectsOversizedPayloadBeforeDecoding(): void
    {
        $file = $this->editablePngFile();
        $controller = $this->createController($file, self::createStub(LoggerInterface::class));

        $hugeDataUrl = 'data:image/png;base64,' . str_repeat('A', 36 * 1024 * 1024);
        $request = new ServerRequest('https://example.com/ajax/save', 'POST')->withParsedBody([
            'target' => '1:/photo.png',
            'mode' => 'copy',
            'image' => $hugeDataUrl,
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(413, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
        self::assertSame('error.invalidImage', $payload['message']);
        self::assertSame('', $payload['detail']);
    }

    #[Test]
    public function rejectsOversizedDimensionsBeforePersistence(): void
    {
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('isFallbackStorage')->willReturn(false);
        $storage->expects($this->never())->method('addFile');

        $folder = self::createStub(Folder::class);
        $folder->method('checkActionPermission')->willReturn(true);

        $file = self::createStub(File::class);
        $file->method('isMissing')->willReturn(false);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getExtension')->willReturn('png');
        $file->method('getCombinedIdentifier')->willReturn('1:/photo.png');
        $file->method('getParentFolder')->willReturn($folder);
        $file->method('checkActionPermission')->willReturn(true);

        $controller = $this->createController($file, self::createStub(LoggerInterface::class));

        $png = $this->pngBinary();
        $oversizedHeader = substr($png, 0, 16)
            . pack('NN', ImageFormatConverter::MAX_DIMENSION + 1, 10)
            . substr($png, 24);

        $request = new ServerRequest('https://example.com/ajax/save', 'POST')->withParsedBody([
            'target' => '1:/photo.png',
            'mode' => 'copy',
            'image' => 'data:image/png;base64,' . base64_encode($oversizedHeader),
        ]);

        $response = $controller->save($request);
        $payload = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
        self::assertSame('error.invalidImage', $payload['message']);
        self::assertSame('', $payload['detail']);
    }

    #[Test]
    public function logsInternalErrorWithoutLeakingExceptionMessageToEditors(): void
    {
        $secretError = 'SQLSTATE[42S02]: /var/www/internal/secret_path failed';
        $file = $this->editablePngFile(overwriteFailure: new \RuntimeException($secretError, 1752999999));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Saving {file} ({mode}) failed: {message}',
                self::callback(static fn(array $context): bool => ($context['message'] ?? '') === $secretError),
            );

        $controller = $this->createController($file, $logger);
        $request = new ServerRequest('https://example.com/ajax/save', 'POST')->withParsedBody([
            'target' => '1:/photo.png',
            'mode' => 'overwrite',
            'image' => 'data:image/png;base64,' . base64_encode($this->pngBinary()),
        ]);

        $response = $controller->save($request);
        $body = (string)$response->getBody();
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
        self::assertSame('error.saveFailed', $payload['message']);
        self::assertSame('', $payload['detail']);
        self::assertStringNotContainsString($secretError, $body);
    }

    private function createController(File $file, LoggerInterface $logger): SaveController
    {
        $resourceFactory = self::createStub(ResourceFactory::class);
        $resourceFactory->method('retrieveFileOrFolderObject')->willReturn($file);
        $converter = new ImageFormatConverter();

        return new SaveController(
            new EditableImageFinder($resourceFactory, $converter),
            new ImagePersistenceService(self::createStub(ProcessedFileRepository::class), $converter),
            new SavedFileDescriber(self::createStub(UriBuilder::class)),
            $logger,
        );
    }

    private function editablePngFile(?\Throwable $overwriteFailure = null): File
    {
        $storage = self::createStub(ResourceStorage::class);
        $storage->method('isFallbackStorage')->willReturn(false);

        $folder = self::createStub(Folder::class);
        $folder->method('checkActionPermission')->willReturn(true);

        $file = self::createStub(File::class);
        $file->method('isMissing')->willReturn(false);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getExtension')->willReturn('png');
        $file->method('getCombinedIdentifier')->willReturn('1:/photo.png');
        $file->method('getParentFolder')->willReturn($folder);
        $file->method('checkActionPermission')->willReturn(true);
        if ($overwriteFailure !== null) {
            $file->method('setContents')->willThrowException($overwriteFailure);
        }

        return $file;
    }

    private function pngBinary(): string
    {
        $image = imagecreatetruecolor(8, 6);
        self::assertInstanceOf(\GdImage::class, $image);
        ob_start();
        imagepng($image);
        $binary = ob_get_clean();
        self::assertIsString($binary);

        return $binary;
    }
}
