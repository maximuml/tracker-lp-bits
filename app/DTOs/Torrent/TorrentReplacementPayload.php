<?php

declare(strict_types=1);

namespace App\DTOs\Torrent;

final readonly class TorrentReplacementPayload
{
    /**
     * @param  array<int|string, mixed>  $dict
     * @param  list<array{0: string, 1: int}>  $fileList
     * @param  array<string, mixed>  $updates
     */
    public function __construct(
        public array $dict,
        public array $fileList,
        public array $updates,
        public string $infoHash,
        public string $piecesHash,
        public string $targetPath,
        public string $temporaryPath,
    ) {}
}
