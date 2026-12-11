<?php

namespace Tests\Support;

class NotionFixtures
{
    public static function page(string $id, string $date, ?string $fileUrl = null, ?int $price = null): array
    {
        return [
            'object' => 'page',
            'id' => $id,
            'parent' => ['type' => 'data_source_id', 'data_source_id' => config('lucky.notion.data_source_id')],
            'in_trash' => false,
            'properties' => [
                config('lucky.notion.property_date') => ['date' => ['start' => $date]],
                config('lucky.notion.property_price') => ['number' => $price],
                config('lucky.notion.property_wallpaper') => [
                    'files' => $fileUrl === null ? [] : [['type' => 'file', 'file' => ['url' => $fileUrl]]],
                ],
            ],
        ];
    }
}
