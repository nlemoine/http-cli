<?php

declare(strict_types=1);

namespace n5s\HttpCli\Tests;

use n5s\HttpCli\Client;
use n5s\HttpCli\Request\RequestOptions;

/**
 * Temporary files created for a request must be gone once the request is over, not when the calling process exits.
 */
final class ClientTemporaryFilesTest extends AbstractHttpCliTestCase
{
    public function testUploadTemporaryFilesAreRemovedAfterTheRequest(): void
    {
        $this->createTestFile('upload', '<?php $file = $_FILES["document"]["tmp_name"]; echo json_encode([$file, is_file($file)]);');

        $response = (new Client($this->testDocumentRoot))->request('POST', 'http://localhost/upload.php', new RequestOptions(multipart: [[
            'name' => 'document',
            'contents' => 'file contents',
            'filename' => 'document.txt',
        ]]));

        [$file, $existedDuringTheRequest] = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($existedDuringTheRequest);
        $this->assertFileDoesNotExist($file);
    }
}
