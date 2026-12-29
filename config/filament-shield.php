<?php

declare(strict_types=1);

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Filament\Resources\AssetMovements\AssetMovementResource;
use App\Filament\Resources\AssetTagLogs\AssetTagLogResource;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\EquipmentUnitCategories\EquipmentUnitCategoryResource;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceTasks\MaintenanceTaskResource;
use App\Filament\Resources\RequestorWorkOrders\RequestorWorkOrderResource;
use App\Filament\Resources\RfidRawLogs\RfidRawLogResource;
use App\Filament\Resources\RfidScannerStatuses\RfidScannerStatusResource;
use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Resources\WorkOrderUpdates\WorkOrderUpdateResource;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Pages\Dashboard;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [

    /*
    |--------------------------------------------------------------------------
    | Shield Resource
    |--------------------------------------------------------------------------
    |
    | Here you may configure the built-in role management resource. You can
    | customize the URL, choose whether to show model paths, group it under
    | a cluster, and decide which permission tabs to display.
    |
    */

    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => true,
            'widgets' => true,
            'resources' => true,
            'custom_permissions' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When your application supports teams, Shield will automatically detect
    | and configure the tenant model during setup. This enables tenant-scoped
    | roles and permissions throughout your application.
    |
    */

    'tenant_model' => null,

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | This value contains the class name of your user model. This model will
    | be used for role assignments and must implement the HasRoles trait
    | provided by the Spatie\Permission package.
    |
    */

    'auth_provider_model' => 'App\\Models\\AppUser',

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    |
    | Here you may define a super admin that has unrestricted access to your
    | application. You can choose to implement this via Laravel's gate system
    | or as a traditional role with all permissions explicitly assigned.
    |
    */

    'super_admin' => [
        'enabled' => true,
        'name' => 'super_admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel User
    |--------------------------------------------------------------------------
    |
    | When enabled, Shield will create a basic panel user role that can be
    | assigned to users who should have access to your Filament panels but
    | don't need any specific permissions beyond basic authentication.
    |
    */

    'panel_user' => [
        'enabled' => true,
        'name' => 'panel_user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Builder
    |--------------------------------------------------------------------------
    |
    | You can customize how permission keys are generated to match your
    | preferred naming convention and organizational standards. Shield uses
    | these settings when creating permission names from your resources.
    |
    | Supported formats: snake, kebab, pascal, camel, upper_snake, lower_snake
    |
    */

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | Shield can automatically generate Laravel policies for your resources.
    | When merge is enabled, the methods below will be combined with any
    | resource-specific methods you define in the resources section.
    |
    */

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
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization
    |--------------------------------------------------------------------------
    |
    | Shield supports multiple languages out of the box. When enabled, you
    | can provide translated labels for permissions to create a more
    | localized experience for your international users.
    |
    */

    'localization' => [
        'enabled' => false,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | Here you can fine-tune permissions for specific Filament resources.
    | Use the 'manage' array to override the default policy methods for
    | individual resources, giving you granular control over permissions.
    |
    */

    'resources' => [
        'subject' => 'resource',
        'manage' => [
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
            AssetMovementResource::class => [
                'viewAny',
                'view',
                'acknowledge',
                'manualOut',
                'manualIn',
                'disregard',
                'addTestLog',
                'receiveEmails',
                'createTrip',
                'print',
            ],
            ArrivalReportResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'respond',
            ],
            MaintenanceInspectionResource::class => [
                'viewAny',
                'view',
                'viewDepartment',
                'create',
                'request',
                'approve',
                'answer',
                'verify',
                'cancel',
            ],
            AssetTagLogResource::class => [
                'viewAny',
                'view',
            ],
            RfidRawLogResource::class => [
                'viewAny',
                'view',
            ],
            RfidScannerStatusResource::class => [
                'viewAny',
                'view',
            ],
            EquipmentResource::class => [
                'viewAssetList',
                'viewEquipmentList',
                'viewAccessoryList',
                'viewServiceVehicleList',
                'viewLocation',
                'viewLifecycleLogs',
                'viewInspections',
                'export',
                'previewExport',
                'allocate',
                'deploy',
                'setToIdle',
                'setToMaintenance',
                'retire',
                'dispose',
                'verifyTripIn',
                'rejectTripIn',
                'verifyTripOut',
                'rejectTripOut',
            ],
            WorkOrderUpdateResource::class => [
                'viewAny',
                'view',
            ],
            WorkOrderResource::class => [
                'export',
                'previewExport',
                'approveWorkOrder',
                'assignWorkOrder',
                'rejectWorkOrder',
                'addUpdate',
                'addReport',
                'rejectCompletion',
                'approveCompletion',
                'cancelWorkOrder',
            ],
            TechnicianWorkOrderResource::class => [
                'addUpdate',
                'addReport',
                'requestCompletion',
                'previewReport',
            ],
            RequestorWorkOrderResource::class => [
                'cancelWorkOrder',
            ],
            MaintenanceTaskResource::class => [
                'export',
                'previewExport',
                'makeWorkOrder',
                'snooze',
                'markAsComplete',
            ],
            EquipmentUnitCategoryResource::class => [
                'allocateCategory',
            ],
        ],
        'exclude' => [
            App\Filament\Resources\Models\Resources\Equipment\EquipmentResource::class,
            App\Filament\Resources\Equipment\Resources\WorkOrders\WorkOrderResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Most Filament pages only require view permissions. Pages listed in the
    | exclude array will be skipped during permission generation and won't
    | appear in your role management interface.
    |
    */

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    |
    | Like pages, widgets typically only need view permissions. Add widgets
    | to the exclude array if you don't want them to appear in your role
    | management interface.
    |
    */

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Permissions
    |--------------------------------------------------------------------------
    |
    | Sometimes you need permissions that don't map to resources, pages, or
    | widgets. Define any custom permissions here and they'll be available
    | when editing roles in your application.
    |
    */

    'custom_permissions' => [
        'PreviewReports' => 'Preview Reports',
        'ExportReports' => 'Export Reports',
        'PreviewActivityLog' => 'Preview Activity Log',
        'ExportActivityLog' => 'Export Activity Log',
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity Discovery
    |--------------------------------------------------------------------------
    |
    | By default, Shield only looks for entities in your default Filament
    | panel. Enable these options if you're using multiple panels and want
    | Shield to discover entities across all of them.
    |
    */

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Policy
    |--------------------------------------------------------------------------
    |
    | Shield can automatically register a policy for role management itself.
    | This lets you control who can manage roles using Laravel's built-in
    | authorization system. Requires a RolePolicy class in your app.
    |
    */

    'register_role_policy' => true,

];
