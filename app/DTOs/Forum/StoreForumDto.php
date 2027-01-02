<?php

declare(strict_types=1);

namespace App\DTOs\Forum;

use App\Support\Cast;
use Illuminate\Http\Request;

/**
 * Immutable DTO for creating a forum.
 */
final readonly class StoreForumDto
{
    public function __construct(
        public string $name,
        public ?string $description,
        public int $forid,
        public int $minclassread,
        public int $minclasswrite,
        public int $minclasscreate,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'forid' => 'required|integer',
            'minclassread' => 'required|integer',
            'minclasswrite' => 'required|integer',
            'minclasscreate' => 'required|integer',
        ]);

        return new self(
            Cast::toStr($validated['name']),
            $validated['description'] !== null ? Cast::toStr($validated['description']) : null,
            Cast::toInt($validated['forid']),
            Cast::toInt($validated['minclassread']),
            Cast::toInt($validated['minclasswrite']),
            Cast::toInt($validated['minclasscreate']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'forid' => $this->forid,
            'minclassread' => $this->minclassread,
            'minclasswrite' => $this->minclasswrite,
            'minclasscreate' => $this->minclasscreate,
        ];
    }
}
