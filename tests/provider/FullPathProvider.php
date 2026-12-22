<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use const UPLOAD_ERR_CANT_WRITE;
use const UPLOAD_ERR_OK;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\UploadedFileTest} and
 * {@see \yii2\extensions\psrbridge\tests\adapter\UploadedFilesPsr7Test} test cases.
 */
final class FullPathProvider
{
    /**
     * @return array<string, array{int}>
     */
    public static function errors(): array
    {
        return [
            'successful upload' => [UPLOAD_ERR_OK],
            'failed upload' => [UPLOAD_ERR_CANT_WRITE],
        ];
    }

    /**
     * @return array<string, array{array<string, array<string, mixed>>, string, string|null}>
     */
    public static function specifications(): array
    {
        $single = [
            'name' => 'report.pdf',
            'type' => 'application/pdf',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_CANT_WRITE,
            'size' => 0,
        ];
        $multiple = [
            'name' => [
                'a.jpg',
                'b.jpg',
            ],
            'type' => [
                'image/jpeg',
                'image/jpeg',
            ],
            'tmp_name' => [
                '',
                '',
            ],
            'error' => [
                UPLOAD_ERR_CANT_WRITE,
                UPLOAD_ERR_CANT_WRITE,
            ],
            'size' => [0, 0],
        ];
        $nested = [
            'name' => ['files' => ['cover' => 'cover.png']],
            'type' => ['files' => ['cover' => 'image/png']],
            'tmp_name' => ['files' => ['cover' => '']],
            'error' => ['files' => ['cover' => UPLOAD_ERR_CANT_WRITE]],
            'size' => ['files' => ['cover' => 0]],
        ];

        return [
            'single file' => [
                [
                    'report' => [
                        ...$single,
                        'full_path' => 'report.pdf',
                    ],
                ],
                'report',
                'report.pdf',
            ],
            'single file without full path' => [
                ['report' => $single],
                'report',
                null,
            ],
            'single file with a full path that is not a string' => [
                [
                    'report' => [
                        ...$single, '
                        full_path' => 7,
                    ],
                ],
                'report',
                null,
            ],
            'first of multiple files in a directory upload' => [
                [
                    'photos' => [
                        ...$multiple,
                        'full_path' => [
                            'album/2026/a.jpg',
                            'album/2026/b.jpg',
                        ],
                    ],
                ],
                'photos[0]',
                'album/2026/a.jpg',
            ],
            'second of multiple files in a directory upload' => [
                [
                    'photos' => [
                        ...$multiple,
                        'full_path' => [
                            'album/2026/a.jpg',
                            'album/2026/b.jpg',
                        ],
                    ],
                ],
                'photos[1]',
                'album/2026/b.jpg',
            ],
            'multiple files without full path' => [
                ['photos' => $multiple],
                'photos[0]',
                null,
            ],
            'multiple files with full paths that are not a list' => [
                [
                    'photos' => [
                        ...$multiple,
                        'full_path' => 'album/2026/a.jpg',
                    ],
                ],
                'photos[0]',
                null,
            ],
            'multiple files with a full path missing for one file' => [
                [
                    'photos' => [
                        ...$multiple,
                        'full_path' => ['album/2026/a.jpg'],
                    ],
                ],
                'photos[1]',
                null,
            ],
            'nested field' => [
                [
                    'Post' => [
                        ...$nested,
                        'full_path' => ['files' => ['cover' => 'media/cover.png']],
                    ],
                ],
                'Post[files][cover]',
                'media/cover.png',
            ],
            'nested field with full paths of another shape' => [
                [
                    'Post' => [
                        'name' => ['files' => ['cover.png']],
                        'type' => ['files' => ['image/png']],
                        'tmp_name' => ['files' => ['']],
                        'error' => ['files' => [UPLOAD_ERR_CANT_WRITE]],
                        'size' => ['files' => [0]],
                        'full_path' => ['files' => 'media/cover.png'],
                    ],
                ],
                'Post[files][0]',
                null,
            ],
        ];
    }
}
