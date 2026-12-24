<?php

declare(strict_types=1);

/*
 * Editor format presets and document limits. Presets are product defaults
 * (they describe canvas sizes, not business rules) and can be extended here.
 */
return [
    'schema_version' => 1,
    'max_document_bytes' => 5 * 1024 * 1024,
    'max_elements_per_page' => 1000,
    'max_tracks' => 30,
    'max_clips' => 2000,
    'presets' => [
        // key => [label, group, width, height, type]
        'instagram-post' => ['Instagram post', 'Social', 1080, 1080, 'design'],
        'instagram-portrait' => ['Instagram portrait', 'Social', 1080, 1350, 'design'],
        'instagram-story' => ['Instagram story', 'Social', 1080, 1920, 'design'],
        'facebook-post' => ['Facebook post', 'Social', 1200, 630, 'design'],
        'tiktok-cover' => ['TikTok cover', 'Social', 1080, 1920, 'design'],
        'youtube-thumbnail' => ['YouTube thumbnail', 'Social', 1280, 720, 'design'],
        'youtube-banner' => ['YouTube banner', 'Social', 2560, 1440, 'design'],
        'linkedin-post' => ['LinkedIn graphic', 'Social', 1200, 627, 'design'],
        'linkedin-banner' => ['LinkedIn banner', 'Social', 1584, 396, 'design'],
        'poster-a3' => ['Poster (A3)', 'Print', 3508, 4961, 'design'],
        'flyer-a4' => ['Flyer (A4)', 'Print', 2480, 3508, 'design'],
        'business-card' => ['Business card', 'Print', 1050, 600, 'design'],
        'presentation-16x9' => ['Presentation 16:9', 'Presentation', 1920, 1080, 'presentation'],
        'presentation-4x3' => ['Presentation 4:3', 'Presentation', 1440, 1080, 'presentation'],
        'ad-square' => ['Square ad', 'Advertisement', 1080, 1080, 'advertisement'],
        'ad-landscape' => ['Landscape ad', 'Advertisement', 1200, 628, 'advertisement'],
        'ad-story' => ['Story ad', 'Advertisement', 1080, 1920, 'advertisement'],
        'video-16x9' => ['Landscape video 16:9', 'Video', 1920, 1080, 'video'],
        'video-9x16' => ['Vertical video 9:16', 'Video', 1080, 1920, 'video'],
        'video-1x1' => ['Square video 1:1', 'Video', 1080, 1080, 'video'],
        'video-4x5' => ['Portrait video 4:5', 'Video', 1080, 1350, 'video'],
    ],
];
