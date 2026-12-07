<?php

/*
 | Inertia settings for MEME OS.
 |
 | `testing.page_paths` tells the assertInertia() helper where the Vue pages live: this project keeps
 | them in resources/js/pages (lower-case, the starter kit's resolver), while Inertia's default is
 | resources/js/Pages.
 */
return [
    'testing' => [
        'ensure_pages_exist' => true,
        'page_paths' => [
            resource_path('js/pages'),
        ],
        'page_extensions' => [
            'vue',
        ],
    ],
];
