<?php

namespace App\Services;

use MongoDB\Collection;

final class OversightMailLogStore
{
    public function __construct(private readonly Collection $collection) {}

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public function append(array $entry): array
    {
        $id = 'oml_'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(3));
        $document = [
            '_id' => $id,
            'at' => now()->toIso8601String(),
            'document_id' => (string) ($entry['document_id'] ?? ''),
            'title' => mb_substr(trim((string) ($entry['title'] ?? '')), 0, 240),
            'channel' => (string) ($entry['channel'] ?? ''),
            'emails' => array_values(array_filter(
                is_array($entry['emails'] ?? null) ? $entry['emails'] : [],
                static fn ($email): bool => is_string($email) && $email !== '',
            )),
            'trigger' => (string) ($entry['trigger'] ?? 'auto'),
            'result' => (string) ($entry['result'] ?? 'sent'),
            'message' => mb_substr(trim((string) ($entry['message'] ?? '')), 0, 400),
            'actor_name' => mb_substr(trim((string) ($entry['actor_name'] ?? 'ระบบ')), 0, 120),
            'actor_username' => mb_substr(trim((string) ($entry['actor_username'] ?? '')), 0, 80),
        ];
        $this->collection->insertOne($document);

        return $this->present($document);
    }

    /**
     * @param  array<int, string>|null  $documentIds
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $limit = 100, ?array $documentIds = null): array
    {
        $filter = [];
        if ($documentIds !== null) {
            $filter['document_id'] = ['$in' => array_values($documentIds)];
        }

        $rows = [];
        foreach ($this->collection->find($filter, ['sort' => ['at' => -1], 'limit' => $limit]) as $doc) {
            $rows[] = $this->present((array) $doc);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function present(array $document): array
    {
        return [
            'id' => (string) ($document['_id'] ?? ''),
            'at' => (string) ($document['at'] ?? ''),
            'document_id' => (string) ($document['document_id'] ?? ''),
            'title' => (string) ($document['title'] ?? ''),
            'channel' => (string) ($document['channel'] ?? ''),
            'emails' => array_values(is_array($document['emails'] ?? null) ? $document['emails'] : []),
            'trigger' => (string) ($document['trigger'] ?? ''),
            'result' => (string) ($document['result'] ?? ''),
            'message' => (string) ($document['message'] ?? ''),
            'actor_name' => (string) ($document['actor_name'] ?? ''),
            'actor_username' => (string) ($document['actor_username'] ?? ''),
        ];
    }
}
