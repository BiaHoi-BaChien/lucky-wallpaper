<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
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
        $body = [
            'page_size' => 100,
            'sorts' => [['timestamp' => 'last_edited_time', 'direction' => 'ascending']],
        ];

        if ($cursor !== null) {
            $body['start_cursor'] = $cursor;
        }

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
        if (count($filters) === 1) {
            $body['filter'] = $filters[0];
        } elseif ($filters !== []) {
            $body['filter'] = ['and' => $filters];
        }

        $path = '/data_sources/'.config('lucky.notion.data_source_id').'/query';
        $propertyIds = $this->candidatePropertyIds();
        if ($propertyIds !== []) {
            $path .= '?'.implode('&', array_map(
                fn (string $id): string => 'filter_properties='.rawurlencode($id),
                $propertyIds,
            ));
        }

        return $this->request('post', $path, $body)->json();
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

    public function getPageBody(string $pageId): string
    {
        $budget = [
            'blocks' => 0,
            'pages' => 0,
            'bytes' => 0,
            'visited' => [],
        ];

        return trim($this->getBlockText($pageId, 0, $budget));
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

    /**
     * @param  array{blocks: int, pages: int, bytes: int, visited: array<string, true>}  $budget
     */
    private function getBlockText(string $blockId, int $depth, array &$budget): string
    {
        $maxDepth = max(0, (int) config('lucky.notion.max_block_depth'));
        if ($depth > $maxDepth || isset($budget['visited'][$blockId])) {
            throw new ExternalApiException('notion_block_traversal_limit', false);
        }
        $budget['visited'][$blockId] = true;

        $cursor = null;
        $lines = [];

        do {
            $budget['pages']++;
            if ($budget['pages'] > max(1, (int) config('lucky.notion.max_block_pages'))) {
                throw new ExternalApiException('notion_block_traversal_limit', false);
            }

            $query = ['page_size' => 100];
            if ($cursor !== null) {
                $query['start_cursor'] = $cursor;
            }

            $response = $this->request('get', '/blocks/'.$blockId.'/children', $query);
            foreach ($response->json('results', []) as $block) {
                $budget['blocks']++;
                if ($budget['blocks'] > max(1, (int) config('lucky.notion.max_blocks'))) {
                    throw new ExternalApiException('notion_block_traversal_limit', false);
                }

                $type = $block['type'] ?? null;
                if (is_string($type)) {
                    $text = $this->plainText(data_get($block, $type.'.rich_text', []));
                    if ($text !== '') {
                        $budget['bytes'] += strlen($text) + ($budget['bytes'] === 0 ? 0 : 1);
                        if ($budget['bytes'] > max(1, (int) config('lucky.notion.max_page_body_bytes'))) {
                            throw new ExternalApiException('notion_block_traversal_limit', false);
                        }
                        $lines[] = $text;
                    }
                }
                if (($block['has_children'] ?? false) === true && isset($block['id'])) {
                    $childText = $this->getBlockText((string) $block['id'], $depth + 1, $budget);
                    if ($childText !== '') {
                        $lines[] = $childText;
                    }
                }
            }
            $cursor = $response->json('next_cursor');
        } while ($response->json('has_more') === true && is_string($cursor));

        return implode("\n", $lines);
    }

    private function plainText(array $richText): string
    {
        return implode('', array_map(
            fn (array $item): string => (string) ($item['plain_text'] ?? data_get($item, 'text.content', '')),
            $richText,
        ));
    }

    private function request(string $method, string $path, array $data = [], ?callable $beforeAttempt = null): Response
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->throttle();
            if ($beforeAttempt !== null) {
                $beforeAttempt();
            }
            $response = $method === 'get'
                ? $this->client()->get($path, $data)
                : $this->client()->{$method}($path, $data);

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() === 429 || $response->serverError()) {
                if ($attempt === 5) {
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
    private function candidatePropertyIds(): array
    {
        if ($this->candidatePropertyIds !== null) {
            return $this->candidatePropertyIds;
        }

        $schema = $this->request('get', '/data_sources/'.config('lucky.notion.data_source_id'))->json('properties', []);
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
