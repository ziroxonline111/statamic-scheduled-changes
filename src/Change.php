<?php

namespace KareliaLabs\ScheduledChanges;

use Illuminate\Support\Carbon;

/**
 * One scheduled change to one entry: the fields it changes, their values
 * when it was scheduled, and when it goes live.
 */
class Change
{
    /** Entry properties a change can hold besides its fields. */
    public const PROPERTIES = ['slug', 'date', 'published'];

    public function __construct(
        public readonly string $id,
        public readonly string $entry,
        public readonly string $collection,
        public readonly string $site,
        public Carbon $when,
        public readonly ?string $user,
        public readonly Carbon $created,
        public readonly array $changes,
        public readonly array $before,
        public ?string $error = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            entry: (string) $data['entry'],
            collection: (string) ($data['collection'] ?? ''),
            site: (string) ($data['site'] ?? ''),
            when: Carbon::parse($data['when'])->utc(),
            user: isset($data['scheduled_by']) ? (string) $data['scheduled_by'] : null,
            created: Carbon::parse($data['scheduled_at'] ?? $data['when'])->utc(),
            changes: (array) ($data['changes'] ?? []),
            before: (array) ($data['before'] ?? []),
            error: $data['error'] ?? null,
        );
    }

    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'entry' => $this->entry,
            'collection' => $this->collection,
            'site' => $this->site,
            'when' => $this->when->copy()->utc()->toIso8601String(),
            'scheduled_by' => $this->user,
            'scheduled_at' => $this->created->copy()->utc()->toIso8601String(),
            'changes' => $this->changes,
            'before' => $this->before,
            'error' => $this->error,
        ], fn ($value) => $value !== null);
    }

    /** The handles of the fields it changes, then the entry properties it changes. */
    public function keys(): array
    {
        return array_merge(
            array_map('strval', array_keys($this->changes['data'] ?? [])),
            array_values(array_intersect(self::PROPERTIES, array_keys($this->changes))),
        );
    }

    public function isDue(?Carbon $now = null): bool
    {
        return $this->when->lte($now ?? Carbon::now());
    }
}
