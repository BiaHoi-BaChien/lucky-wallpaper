<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
use App\Exceptions\NotionSyncYield;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class NotionClient
{
    public function isConfigured(): bool
    {
        return trim((string) config('lucky.notion.token')) !== '';
    }

    /** @var array<int, string>|null */
    private ?array $candidatePropertyIds = null;

    public function queryDataSource(?string $cursor = null, ?string $editedAfter = null, ?string $date = null): array
    {
        $filters = [];
        if ($editedAfter !== null) {
            $filters[] = [
                'timestamp' => 'last_edited_time',
                'last_edited_time' => ['on_or_after' => $editedAfter],
            ];
        }
        if ($date !== null) {
            $filters[] = [
                'property' => config('lucky.notion.property_date'),
                'date' => ['equals' => $date],
            ];
        }

        return $this->queryCandidates($cursor, $filters, $date === null);
    }

    public function queryRestoreRange(?string $cursor, string $dateFrom, string $dateTo): array
    {
        $property = config('lucky.notion.property_date');

        return $this->queryCandidates($cursor, [
            ['property' => $property, 'date' => ['on_or_after' => $dateFrom]],
            ['property' => $property, 'date' => ['on_or_before' => $dateTo]],
        ], true);
    }

    private function queryCandidates(?string $cursor, array $filters, bool $restore): array
    {
        $body = [
            'page_size' => 100,
            'sorts' => [['timestamp' => 'last_edited_time', 'direction' => 'ascending']],
        ];
        if ($cursor !== null) {
            $body['start_cursor'] = $cursor;
        }
        if (count($filters) === 1) {
            $body['filter'] = $filters[0];
        } elseif ($filters !== []) {
            $body['filter'] = ['and' => $filters];
        }

        $path = '/data_sources/'.config('lucky.notion.data_source_id').'/query';
        $propertyIds = $this->candidatePropertyIds($restore);
        if ($propertyIds !== []) {
            $path .= '?'.implode('&', array_map(
                fn (string $id): string => 'filter_properties='.rawurlencode($id),
                $propertyIds,
            ));
        }

        return $this->request('post', $path, $body, restore: $restore)->json();
    }

    public function getPage(string $pageId): array
    {
        return $this->request('get', '/pages/'.$pageId)->json();
    }

    public function getWallpaperPage(string $pageId, string $date): array
    {
        $page = $this->getPage($pageId);
        $this->assertWallpaperPage($page, $pageId, $date);

        return $page;
    }

    private function assertWallpaperPage(array $page, string $pageId, string $date): void
    {
        $canonicalId = static fn (string $id): string => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id)
            ? strtolower(str_replace('-', '', $id)) : strtolower($id);
        $sourceId = (string) config('lucky.notion.data_source_id');
        if ($sourceId === '' || $pageId === '' || ($page['object'] ?? null) !== 'page'
            || $canonicalId((string) ($page['id'] ?? '')) !== $canonicalId($pageId)
            || data_get($page, 'parent.type') !== 'data_source_id'
            || $canonicalId((string) data_get($page, 'parent.data_source_id')) !== $canonicalId($sourceId)
            || ($page['in_trash'] ?? $page['archived'] ?? null) !== false || ($page['archived'] ?? false) !== false
            || $this->parseCandidate($page)['target_date'] !== $date) {
            throw new ExternalApiException('notion_wallpaper_page_mismatch');
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function findPagesByDate(string $date): array
    {
        $matches = [];
        $cursor = null;

        do {
            $page = $this->queryDataSource($cursor, date: $date);
            foreach ($page['results'] ?? [] as $result) {
                if ($this->parseCandidate($result)['target_date'] === $date) {
                    $matches[] = $result;
                }
            }
            $cursor = $page['next_cursor'] ?? null;
        } while (($page['has_more'] ?? false) === true && is_string($cursor));

        return $matches;
    }

    public function getPageBody(string $pageId, ?NotionSyncTraversalBudget $syncBudget = null): string
    {
        $state = $syncBudget?->resume($pageId) ?? [
            'page_id' => $pageId,
            'pending' => [[$pageId, 0, null]],
            'visited' => [],
            'lines' => [],
            'blocks' => 0,
            'bytes' => 0,
        ];

        // A stack of text and [block ID, depth, cursor] requests preserves
        // depth-first order across deliveries without storing API responses.
        while ($state['pending'] !== []) {
            $step = array_pop($state['pending']);
            if (is_string($step)) {
                $state['lines'][] = $step;

                continue;
            }
            [$id, $depth, $cursor] = $step;
            $key = hash('sha256', $id."\0".$cursor);
            if (isset($state['visited'][$key])
                || count($state['visited']) >= max(1, (int) config('lucky.notion.max_block_pages'))
                || $depth > max(0, (int) config('lucky.notion.max_block_depth'))) {
                throw new ExternalApiException('notion_block_traversal_limit');
            }

            $query = ['page_size' => 100];
            if ($cursor !== null) {
                $query['start_cursor'] = $cursor;
            }
            try {
                $syncBudget?->consumePage();
                $response = $this->request('get', '/blocks/'.$id.'/children', $query, restore: $syncBudget !== null);
            } catch (NotionSyncYield|ConnectionException|ExternalApiException $exception) {
                if (! $exception instanceof ExternalApiException || $exception->retryable) {
                    $state['pending'][] = $step;
                    $syncBudget?->suspend($state);
                }

                throw $exception;
            }

            $state['visited'][$key] = true;
            $this->scheduleBlocks($state, $response, $id, $depth, $syncBudget);
        }

        return trim(implode("\n", $state['lines']));
    }

    public function parseCandidate(array $page): array
    {
        $properties = $page['properties'] ?? [];
        $dateProperty = $properties[config('lucky.notion.property_date')] ?? [];
        $priceProperty = $properties[config('lucky.notion.property_price')] ?? [];
        $titleProperty = $properties[config('lucky.notion.property_title')] ?? [];

        $date = data_get($dateProperty, 'date.start');
        $price = $priceProperty['number'] ?? null;
        $wholePrice = is_numeric($price) ? filter_var($price, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        $title = $this->plainText($titleProperty['title'] ?? $titleProperty['rich_text'] ?? []);

        return [
            'page_id' => (string) ($page['id'] ?? ''),
            'target_date' => is_string($date) ? substr($date, 0, 10) : null,
            'price_vnd' => $wholePrice === false ? null : $wholePrice,
            'title' => trim($title),
            'last_edited_time' => (string) ($page['last_edited_time'] ?? ''),
        ];
    }

    public function updateResult(string $pageId, string $date, int $priceVnd, ?string $fileUploadId = null, ?string $fileName = null): void
    {
        $properties = [
            config('lucky.notion.property_price') => ['number' => $priceVnd],
        ];

        if ($fileUploadId !== null && $fileName !== null) {
            $properties[config('lucky.notion.property_wallpaper')] = [
                'files' => [[
                    'type' => 'file_upload',
                    'name' => $fileName,
                    'file_upload' => ['id' => $fileUploadId],
                ]],
            ];
        }

        $this->request('patch', '/pages/'.$pageId, ['properties' => $properties], fn () => $this->getWallpaperPage($pageId, $date));
    }

    public function createWallpaperPage(array $wallpaper): string
    {
        $response = $this->request('post', '/pages', [
            'parent' => [
                'type' => 'data_source_id',
                'data_source_id' => config('lucky.notion.data_source_id'),
            ],
            'properties' => [
                config('lucky.notion.property_date') => [
                    'date' => ['start' => $wallpaper['target_date']],
                ],
                config('lucky.notion.property_title') => [
                    'title' => [['type' => 'text', 'text' => ['content' => $wallpaper['title']]]],
                ],
                config('lucky.notion.property_price') => [
                    'number' => $wallpaper['price_vnd'],
                ],
            ],
            'children' => array_map(
                fn (string $text): array => [
                    'object' => 'block',
                    'type' => 'paragraph',
                    'paragraph' => [
                        'rich_text' => [[
                            'type' => 'text',
                            'text' => ['content' => $text],
                        ]],
                    ],
                ],
                mb_str_split((string) $wallpaper['body'], 1800),
            ),
        ]);

        return (string) $response->json('id');
    }

    public function uploadFile(string $bytes, string $fileName): string
    {
        $created = $this->request('post', '/file_uploads', [
            'mode' => 'single_part',
            'filename' => $fileName,
            'content_type' => 'image/jpeg',
        ]);
        $uploadId = (string) $created->json('id');

        if ($uploadId === '') {
            throw new ExternalApiException('notion_invalid_upload', false);
        }

        $this->throttle();
        $response = $this->client()
            ->attach('file', $bytes, $fileName, ['Content-Type' => 'image/jpeg'])
            ->post('/file_uploads/'.$uploadId.'/send');

        $this->ensureSuccess($response);

        return $uploadId;
    }

    public function wallpaperFileUrl(array $page): ?string
    {
        $files = data_get($page, 'properties.'.config('lucky.notion.property_wallpaper').'.files', []);
        $file = is_array($files) ? ($files[0] ?? null) : null;
        if (! is_array($file)) {
            return null;
        }

        return ($file['type'] ?? null) === 'file' ? data_get($file, 'file.url') : null;
    }

    public function hasWallpaperImage(?string $pageId, string $date): bool
    {
        if ($pageId === null || $pageId === '' || ! $this->isConfigured()) {
            return false;
        }

        try {
            // Page rendering must not wait for the background-sync retry budget.
            $response = $this->client()
                ->connectTimeout(2)
                ->timeout(3)
                ->withoutRedirecting()
                ->get('/pages/'.$pageId);
            $this->ensureSuccess($response);
            $page = $response->json();
            if (! is_array($page)) {
                return false;
            }
            $this->assertWallpaperPage($page, $pageId, $date);
            $url = $this->wallpaperFileUrl($page);

            return $url !== null && $url !== '';
        } catch (ExternalApiException|ConnectionException $exception) {
            report($exception);

            return false;
        }
    }

    private function scheduleBlocks(
        array &$state,
        Response $response,
        string $id,
        int $depth,
        ?NotionSyncTraversalBudget $syncBudget,
    ): void {
        $blocks = $response->json('results', []);
        if (! is_array($blocks) || count($blocks) > 100) {
            throw new ExternalApiException('notion_block_traversal_limit');
        }
        $state['blocks'] += count($blocks);
        $maxBytes = max(1, (int) config('lucky.notion.max_page_body_bytes'));
        $previousBytes = $state['bytes'];
        $steps = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if (is_string($type)) {
                $text = $this->plainText(data_get($block, $type.'.rich_text', []));
                if ($text !== '') {
                    $state['bytes'] += strlen($text) + ($state['bytes'] === 0 ? 0 : 1);
                    if ($state['bytes'] > $maxBytes) {
                        break;
                    }
                    $steps[] = $text;
                }
            }
            if (($block['has_children'] ?? false) === true) {
                $child = $block['id'] ?? null;
                if (! is_string($child) || $child === '' || strlen($child) > 255) {
                    $syncBudget?->consumeContent(count($blocks), $state['bytes'] - $previousBytes);
                    throw new ExternalApiException('notion_block_traversal_limit');
                }
                $steps[] = [$child, $depth + 1, null];
            }
        }

        // Even a page skipped with a warning consumes the shared run budget.
        $syncBudget?->consumeContent(count($blocks), $state['bytes'] - $previousBytes);
        if ($state['blocks'] > max(1, (int) config('lucky.notion.max_blocks')) || $state['bytes'] > $maxBytes) {
            throw new ExternalApiException('notion_block_traversal_limit');
        }

        if ($response->json('has_more') === true) {
            $cursor = $response->json('next_cursor');
            if (! is_string($cursor) || trim($cursor) === '' || strlen($cursor) > 2048) {
                throw new ExternalApiException('notion_block_traversal_limit');
            }
            $state['pending'][] = [$id, $depth, $cursor];
        }
        foreach (array_reverse($steps) as $step) {
            $state['pending'][] = $step;
        }
    }

    private function plainText(array $richText): string
    {
        return implode('', array_map(
            fn (array $item): string => (string) ($item['plain_text'] ?? data_get($item, 'text.content', '')),
            $richText,
        ));
    }

    private function request(string $method, string $path, array $data = [], ?callable $beforeAttempt = null, bool $restore = false): Response
    {
        // Restore retries belong to the queue so each HTTP attempt is charged.
        $attempts = $restore ? 1 : 6;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $this->throttle();
            if ($beforeAttempt !== null) {
                $beforeAttempt();
            }
            $client = $this->client();
            if ($restore) {
                $client->connectTimeout(5)->timeout(12)->withoutRedirecting();
            }
            $response = $client->{$method}($path, $data);

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() === 429 || $response->serverError()) {
                if ($restore && $response->status() === 429) {
                    throw new ExternalApiException('notion_temporarily_unavailable', true,
                        retryAfter: min(300, max(5, (int) $response->header('Retry-After'))));
                }
                if ($attempt === $attempts - 1) {
                    break;
                }
                $retryAfter = max(1, (int) $response->header('Retry-After'));
                sleep($response->status() === 429 ? $retryAfter : min(2 ** $attempt, 16));

                continue;
            }

            $this->ensureSuccess($response);
        }

        throw new ExternalApiException('notion_temporarily_unavailable', true);
    }

    private function client(): PendingRequest
    {
        $token = (string) config('lucky.notion.token');
        if ($token === '') {
            throw new ExternalApiException('notion_not_configured', false);
        }

        return Http::baseUrl('https://api.notion.com/v1')
            ->withToken($token)
            ->withHeaders(['Notion-Version' => config('lucky.notion.version')])
            ->acceptJson()
            ->timeout(60);
    }

    /** @return array<int, string> */
    private function candidatePropertyIds(bool $restore): array
    {
        if ($this->candidatePropertyIds !== null) {
            return $this->candidatePropertyIds;
        }

        $schema = $this->request('get', '/data_sources/'.config('lucky.notion.data_source_id'), restore: $restore)->json('properties', []);
        $wanted = [
            config('lucky.notion.property_date'),
            config('lucky.notion.property_price'),
            config('lucky.notion.property_title'),
        ];
        $ids = [];
        foreach ($wanted as $name) {
            $id = data_get($schema, $name.'.id');
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        return $this->candidatePropertyIds = $ids;
    }

    private function ensureSuccess(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw new ExternalApiException(
            'notion_http_'.$response->status(),
            $response->status() === 429 || $response->serverError(),
        );
    }

    private function throttle(): void
    {
        if (! app()->environment('testing')) {
            usleep(500_000);
        }
    }
}
