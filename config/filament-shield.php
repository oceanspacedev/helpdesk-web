<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [
    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => false,
            'widgets' => false,
            'resources' => true,
            'custom_permissions' => true,
        ],
    ],

    'tenant_model' => null,

    'auth_provider_model' => App\Models\User::class,

    'super_admin' => [
        'enabled' => true,
        'name' => 'Super Admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    // Dimatikan: fitur ini hanya berjalan di request web dan mencabut role
    // saat akun dihapus. Role 'User' diberikan App\Models\User saat akun dibuat.
    'panel_user' => [
        'enabled' => false,
        'name' => 'User',
    ],

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        // Key custom_permissions di bawah dipakai persis seperti tertulis.
        'format_custom_permission_keys' => false,
    ],

    'policies' => [
        'path' => app_path('Policies'),
        'merge' => true,
        'generate' => true,
        'methods' => [
            'viewAny',
            'view',
            'create',
            'update',
            'delete',
            'deleteAny',
            'restore',
            'forceDelete',
            'forceDeleteAny',
            'restoreAny',
            'replicate',
            'reorder',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
            'impersonate',
        ],
    ],

    'localization' => [
        'enabled' => false,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    'resources' => [
        'subject' => 'model',
        'manage' => [
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
            // "Masuk sebagai" (filament-impersonate): menghasilkan Impersonate:User,
            // diperiksa UserPolicy::impersonate().
            App\Filament\Resources\UserResource::class => [
                'impersonate',
            ],
        ],
        // "Pengajuan Saya" hanya baca dan terbuka untuk semua pengguna panel
        // (dibatasi ke pengajuan miliknya sendiri), jadi tanpa permission.
        'exclude' => [
            App\Filament\Resources\ExternalSubmissionResource::class,
        ],
    ],

    // Tidak ada halaman atau widget yang dijaga permission Shield (tab-nya pun
    // mati di shield_resource.tabs), jadi semuanya dikecualikan supaya
    // permission yang tidak pernah diperiksa tidak ikut dibuat. Halaman atau
    // widget baru yang benar-benar memeriksa permission tidak didaftarkan di sini.
    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
            App\Filament\Pages\HelpdeskMcpSettings::class,
            App\Filament\Pages\MyProfile::class,
            Apriansyahrs\MekayaTheme\Auth\MekayaChangePassword::class,
        ],
    ],

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
            App\Filament\Widgets\SlaPerformanceWidget::class,
            App\Filament\Widgets\SlaPerformanceChart::class,
            App\Filament\Widgets\SlaLevelChart::class,
            App\Filament\Widgets\TicketStatusesChart::class,
            Awcodes\Overlook\Widgets\OverlookWidget::class,
        ],
    ],

    'custom_permissions' => [
        'ViewAny:Comment' => 'View Any Comment',
        'View:Comment' => 'View Comment',
        'Create:Comment' => 'Create Comment',
        'Update:Comment' => 'Update Comment',
        'Delete:Comment' => 'Delete Comment',
        'Restore:Comment' => 'Restore Comment',
        'ForceDelete:Comment' => 'Force Delete Comment',
        // Horizon dan Log Viewer (App\Support\ObservabilityAccess). Tanpa daftar
        // ini, menyimpan role di halaman Roles menghapus permission-nya.
        'View:Horizon' => 'Lihat Horizon (termasuk retry job)',
        'View:LogViewer' => 'Lihat Log Viewer',
        'Download:LogViewer' => 'Unduh file log',
        'Delete:LogViewer' => 'Hapus file log',
    ],

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    'register_role_policy' => true,
];
