<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Exceptions\NexusException;
use App\Services\UploadFileService;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::SERVICE_INTEGRATION)]
final class UploadFileListTest extends TestCase
{
    public function test_string_path_is_rejected_with_a_validation_message(): void
    {
        $this->expectException(NexusException::class);

        app(UploadFileService::class)->getFileListInfo(['files' => [['length' => 1, 'path' => 'a.txt']]], 'dir');
    }

    public function test_list_path_is_joined(): void
    {
        $info = app(UploadFileService::class)->getFileListInfo(['files' => [['length' => 1, 'path' => ['a', 'b.txt']]]], 'dir');

        $this->assertSame([['a/b.txt', 1]], $info['fileList']);
    }
}
