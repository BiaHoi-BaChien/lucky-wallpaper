<?php

return [
    'page_paths' => [resource_path('js/pages')],

    'history' => [
        'encrypt' => true,
    ],

    'testing' => [
        'ensure_pages_exist' => true,
        'page_paths' => [resource_path('js/pages')],
        'page_extensions' => ['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'],
    ],
];
