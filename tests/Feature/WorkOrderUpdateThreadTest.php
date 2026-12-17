<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Resources\WorkOrders\Pages\ViewWorkOrder as EquipmentViewWorkOrder;
use App\Filament\Resources\TechnicianWorkOrders\Pages\ViewTechnicianWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Mail\WorkOrderAssignedMail;
use App\Mail\WorkOrderUpdateMail;
use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use App\Services\WorkOrders\WorkOrderThread;
use App\Support\Media\UpdateAttachments;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Updates of a work order are emailed into one thread with its technicians and responsible manager; the email links
 * to EMS, where they add their own.
 */
class WorkOrderUpdateThreadTest extends TestCase
{
    private Equipment $equipment;

    private AppUser $manager;

    private AppUser $firstTechnician;

    private AppUser $secondTechnician;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'activitylog.enabled' => false,
            'mail.from.address' => 'emms-noreply@example.com',
        ]);
        Mail::fake();

        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();

        Schema::create('app_users', function (Blueprint $table): void {
            $table->id('user_id');
            $table->string('user_fname')->nullable();
            $table->string('user_lname')->nullable();
            $table->string('user_email')->nullable();
            $table->unsignedBigInteger('user_dep_id')->nullable();
            $table->boolean('is_active')->default(true);
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code')->nullable();
            $table->string('dep_name')->nullable();
        });

        Schema::create('asset_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name')->unique();
        });

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->foreignId('asset_type_id')->nullable()->constrained('asset_types');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('eqm_eqmm_id')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_prc_code')->nullable()->unique();
        });

        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title');
            $table->string('status_color')->nullable();
            $table->string('status_icon')->nullable();
        });

        Schema::create('actions', function (Blueprint $table): void {
            $table->string('a_id')->primary();
            $table->string('a_name')->nullable();
            $table->string('a_past_tense')->nullable();
        });

        Schema::create('priorities', function (Blueprint $table): void {
            $table->id('prio_id');
            $table->string('prio_name');
        });

        // The inspections tab on the work order page counts the unit's inspections.
        Schema::create('maintenance_inspections', function (Blueprint $table): void {
            $table->id();
            $table->string('equipment_prc_code')->nullable();
            $table->string('department_code')->nullable();
        });

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id('wo_id');
            $table->string('wo_no');
            $table->unsignedBigInteger('wo_eqm_id');
            $table->unsignedBigInteger('wo_dep_id')->nullable();
            $table->unsignedBigInteger('wo_prio_id')->nullable();
            $table->unsignedBigInteger('wo_mt_id')->nullable();
            $table->string('wo_status_id')->nullable();
            $table->text('wo_req_desc')->nullable();
            $table->text('wo_desc')->nullable();
            $table->text('wo_attachments')->nullable();
            $table->unsignedBigInteger('wo_created_by')->nullable();
            $table->timestamp('wo_created_dt')->nullable();
            $table->timestamp('wo_requested_dt')->nullable();
            $table->timestamp('wo_closed_dt')->nullable();
        });

        Schema::create('work_order_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('woa_wo_id');
            $table->unsignedBigInteger('woa_worker_id');
        });

        Schema::create('work_order_logs', function (Blueprint $table): void {
            $table->id('wol_id');
            $table->unsignedBigInteger('wol_wo_id');
            $table->string('wol_a_id')->nullable();
            $table->string('wol_status_id')->nullable();
            $table->string('wol_a_log')->nullable();
            $table->string('wol_status_log')->nullable();
            $table->text('wol_note')->nullable();
            $table->unsignedBigInteger('wol_by')->nullable();
            $table->timestamp('wol_dt')->nullable();
        });

        Schema::create('work_order_log_updates', function (Blueprint $table): void {
            $table->id('wolu_id');
            $table->unsignedBigInteger('wolu_wo_id');
            $table->text('wolu_update_note');
            $table->text('wolu_attachments')->nullable();
            $table->unsignedBigInteger('wolu_by')->nullable();
            $table->timestamp('wolu_dt')->nullable();
            $table->string('wolu_source')->nullable();
            $table->string('wolu_gmail_message_id')->nullable()->unique();
            $table->string('wolu_gmail_thread_id')->nullable();
            $table->string('wolu_sender_email')->nullable();
            $table->string('wolu_reply_subject')->nullable();
            $table->string('wolu_reply_token')->nullable();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AssetType::flushIdCache();

        foreach ([
            'manager' => ['ViewAny:WorkOrderResource', 'View:WorkOrderResource', 'AddUpdate:WorkOrderResource'],
            'technician' => ['ViewAny:TechnicianWorkOrderResource', 'View:TechnicianWorkOrderResource', 'AddUpdate:TechnicianWorkOrderResource'],
            'requestor' => [],
        ] as $roleName => $permissions) {
            $role = Role::create(['name' => $roleName, 'guard_name' => 'web']);

            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
            }
        }

        DB::table('departments')->insert(['dep_id' => 1, 'dep_code' => 'MECH', 'dep_name' => 'Mechanical']);
        DB::table('statuses')->insert(['status_id' => 'inprog', 'status_title' => 'In Progress', 'status_color' => 'info']);

        $this->equipment = Equipment::factory()->equipment()->create(['eqm_name' => 'Forklift 3']);
        $this->manager = $this->user('Mara', 'manager@example.com', 'manager');
        $this->firstTechnician = $this->user('Tomas', 'tomas@example.com', 'technician');
        $this->secondTechnician = $this->user('Tina', 'tina@example.com', 'technician');

        Filament::setCurrentPanel('admin');
    }

    private function user(string $firstName, string $email, string $role, bool $active = true): AppUser
    {
        $user = AppUser::create(['user_fname' => $firstName, 'user_lname' => 'Cruz', 'user_email' => $email, 'user_dep_id' => 1, 'is_active' => $active]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  list<AppUser>|null  $technicians
     */
    private function workOrder(?AppUser $createdBy = null, ?array $technicians = null): WorkOrder
    {
        $workOrder = WorkOrder::query()->forceCreate([
            'wo_no' => 'WOM261204001',
            'wo_eqm_id' => $this->equipment->eqm_id,
            'wo_dep_id' => 1,
            'wo_status_id' => 'inprog',
            'wo_created_by' => ($createdBy ?? $this->manager)->user_id,
            'wo_created_dt' => now(),
        ]);

        $workOrder->workers()->sync(collect($technicians ?? [$this->firstTechnician, $this->secondTechnician])->pluck('user_id')->all());

        return $workOrder;
    }

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    private function assertUpdateEmailedTo(array $to, array $cc = []): void
    {
        Mail::assertQueued(WorkOrderUpdateMail::class, 1);
        Mail::assertQueued(WorkOrderUpdateMail::class, function (WorkOrderUpdateMail $mail) use ($to, $cc): bool {
            return collect($mail->to)->pluck('address')->all() === $to
                && collect($mail->cc)->pluck('address')->sort()->values()->all() === collect($cc)->sort()->values()->all();
        });
    }

    public function test_a_managers_update_is_emailed_to_the_assigned_technicians(): void
    {
        $workOrder = $this->workOrder();
        $this->actingAs($this->manager);

        Livewire::test(ViewWorkOrder::class, ['record' => $workOrder->wo_id])
            ->callAction('addUpdate', ['wolu_update_note' => 'Parts arrive tomorrow morning.'])
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('Parts arrive tomorrow morning.', WorkOrderLogUpdate::query()->sole()->wolu_update_note);
        $this->assertUpdateEmailedTo(['tomas@example.com'], ['tina@example.com']);
    }

    public function test_the_equipments_work_order_page_also_emails_the_update(): void
    {
        $workOrder = $this->workOrder();
        // The equipment pages need more permissions than this test sets up; a super admin passes them all.
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $this->manager->assignRole('super_admin');
        $this->actingAs($this->manager);

        Livewire::test(EquipmentViewWorkOrder::class, ['record' => $workOrder->wo_id, 'parentRecord' => $this->equipment])
            ->callAction('addUpdate', ['wolu_update_note' => 'Checked the hose.'])
            ->assertHasNoFormErrors();

        $this->assertUpdateEmailedTo(['tomas@example.com'], ['tina@example.com']);
    }

    public function test_a_technicians_update_goes_to_the_other_technicians_and_the_manager_who_assigned_a_requesters_work_order(): void
    {
        $requestor = $this->user('Rita', 'rita@example.com', 'requestor');
        $approvingManager = $this->user('Mario', 'mario@example.com', 'manager');
        $workOrder = $this->workOrder(createdBy: $requestor);
        DB::table('work_order_logs')->insert(['wol_wo_id' => $workOrder->wo_id, 'wol_a_id' => 'as', 'wol_by' => $approvingManager->user_id, 'wol_dt' => now()]);

        $this->actingAs($this->firstTechnician);

        Livewire::test(ViewTechnicianWorkOrder::class, ['record' => $workOrder->wo_id])
            ->callAction('addUpdate', ['wolu_update_note' => 'Replaced the seal, testing now.'])
            ->assertHasNoFormErrors();

        $this->assertSame($this->firstTechnician->user_id, WorkOrderLogUpdate::query()->sole()->wolu_by);
        $this->assertUpdateEmailedTo(['tina@example.com'], ['mario@example.com']);
    }

    public function test_the_manager_who_created_the_work_order_gets_the_technicians_updates(): void
    {
        $workOrder = $this->workOrder();

        $recipients = app(WorkOrderThread::class)->recipients($workOrder, $this->firstTechnician);

        $this->assertEqualsCanonicalizing(['tina@example.com', 'manager@example.com'], $recipients->pluck('user_email')->all());
    }

    public function test_inactive_people_and_the_author_are_left_out(): void
    {
        $inactive = $this->user('Ivan', 'ivan@example.com', 'technician', active: false);
        $workOrder = $this->workOrder(technicians: [$this->firstTechnician, $inactive]);

        $recipients = app(WorkOrderThread::class)->recipients($workOrder, $this->manager);

        $this->assertSame(['tomas@example.com'], $recipients->pluck('user_email')->all());
    }

    public function test_nothing_is_sent_when_nobody_else_is_on_the_work_order(): void
    {
        $workOrder = $this->workOrder(technicians: []);
        $update = WorkOrderLogUpdate::create(['wolu_wo_id' => $workOrder->wo_id, 'wolu_update_note' => 'Note to self', 'wolu_by' => $this->manager->user_id, 'wolu_dt' => now()]);

        $this->assertTrue(app(WorkOrderThread::class)->share($update)->isEmpty());
        Mail::assertNothingQueued();
    }

    public function test_the_update_email_continues_the_assignment_emails_thread(): void
    {
        $workOrder = $this->workOrder();
        $update = WorkOrderLogUpdate::create(['wolu_wo_id' => $workOrder->wo_id, 'wolu_update_note' => "Line one\nLine <two>", 'wolu_by' => $this->manager->user_id, 'wolu_dt' => now()]);
        $root = "wo-{$workOrder->wo_id}@example.com";

        $this->assertSame($root, (new WorkOrderAssignedMail($workOrder))->headers()->messageId);

        $mail = new WorkOrderUpdateMail($update);
        $headers = $mail->headers();

        $this->assertSame("wou-{$update->wolu_id}@example.com", $headers->messageId);
        $this->assertSame("<{$root}>", $headers->referencesString());
        $this->assertSame(['In-Reply-To' => "<{$root}>"], $headers->text);

        $mail->assertHasSubject('Re: [WO:WOM261204001] Action Required');
        $this->assertEmpty($mail->envelope()->replyTo);
        $mail->assertSeeInHtml('Mara Cruz');
        $mail->assertSeeInHtml('Line one<br />', false);
        $mail->assertSeeInHtml('Line &lt;two&gt;', false);
        $mail->assertDontSeeInHtml('reply above this line');
        $mail->assertDontSeeInHtml('Reply or Reply All');
        $mail->assertSeeInHtml('Open the work order in EMS');
        (new WorkOrderAssignedMail($workOrder))->assertDontSeeInHtml('Reply or Reply All');
        (new WorkOrderAssignedMail($workOrder))->assertSeeInHtml('Open the work order in EMS');
    }

    public function test_only_photos_within_the_size_limits_are_emailed(): void
    {
        $diskName = config('filament.default_filesystem_disk');
        Storage::fake($diskName);
        $disk = Storage::disk($diskName);
        $disk->put('updates/photo.jpg', $this->jpeg());
        $disk->put('updates/movie.jpg', 'MZ not really a photo');
        $disk->put('updates/report.pdf', '%PDF-1.4 a document');
        $disk->put('updates/too-big.jpg', $this->jpegOfSize(UpdateAttachments::MAX_FILE_BYTES + 1));
        $disk->put('updates/a.jpg', $this->jpegOfSize(UpdateAttachments::MAX_FILE_BYTES));
        $disk->put('updates/b.jpg', $this->jpegOfSize(UpdateAttachments::MAX_FILE_BYTES));
        $disk->put('updates/c.jpg', $this->jpegOfSize(UpdateAttachments::MAX_FILE_BYTES));

        $workOrder = $this->workOrder();
        $update = WorkOrderLogUpdate::create([
            'wolu_wo_id' => $workOrder->wo_id,
            'wolu_update_note' => 'Photos of the damage',
            'wolu_attachments' => ['updates/photo.jpg', 'updates/movie.jpg', 'updates/report.pdf', 'updates/too-big.jpg', 'updates/a.jpg', 'updates/b.jpg', 'updates/c.jpg'],
            'wolu_by' => $this->manager->user_id,
            'wolu_dt' => now(),
        ]);

        $mail = new WorkOrderUpdateMail($update);

        // c.jpg would take the email past 15 MB.
        $this->assertSame(['photo.jpg', 'a.jpg', 'b.jpg'], array_map(
            fn (Attachment $attachment): ?string => $attachment->attachWith(fn (string $path): string => $path, fn ($data, Attachment $file): ?string => $file->as),
            $mail->attachments(),
        ));
        $mail->assertSeeInHtml('4 are too large to send by email');
    }

    public function test_update_photos_and_note_are_limited_on_the_server(): void
    {
        $workOrder = $this->workOrder();
        $this->actingAs($this->manager);

        $addUpdate = fn (array $data) => Livewire::test(ViewWorkOrder::class, ['record' => $workOrder->wo_id])
            ->callAction('addUpdate', ['wolu_update_note' => 'See attached', ...$data]);

        $addUpdate(['wolu_attachments' => [UploadedFile::fake()->create('clip.mp4', 500, 'video/mp4')]])->assertHasFormErrors(['wolu_attachments']);
        $addUpdate(['wolu_attachments' => [UploadedFile::fake()->createWithContent('report.pdf', '%PDF-1.4 a document')]])->assertHasFormErrors(['wolu_attachments']);
        $addUpdate(['wolu_attachments' => [UploadedFile::fake()->createWithContent('big.jpg', $this->jpegOfSize(UpdateAttachments::MAX_FILE_BYTES + 1))]])->assertHasFormErrors(['wolu_attachments']);
        $addUpdate(['wolu_attachments' => array_map(fn (int $i) => UploadedFile::fake()->image("photo{$i}.jpg"), range(1, UpdateAttachments::MAX_FILES + 1))])->assertHasFormErrors(['wolu_attachments']);
        $addUpdate(['wolu_attachments' => [UploadedFile::fake()->createWithContent('photo.jpg', 'MZ a program renamed to look like a photo')]])->assertHasFormErrors(['wolu_attachments']);
        $addUpdate(['wolu_update_note' => str_repeat('a', WorkOrderLogUpdate::MAX_NOTE_LENGTH + 1)])->assertHasFormErrors(['wolu_update_note' => 'max']);

        $this->assertSame(0, WorkOrderLogUpdate::query()->count());
        Mail::assertNothingQueued();

        $addUpdate(['wolu_update_note' => str_repeat('a', WorkOrderLogUpdate::MAX_NOTE_LENGTH)])->assertHasNoFormErrors();
        $this->assertSame(1, WorkOrderLogUpdate::query()->count());
    }

    public function test_a_real_photo_is_accepted(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $workOrder = $this->workOrder();
        $this->actingAs($this->manager);

        Livewire::test(ViewWorkOrder::class, ['record' => $workOrder->wo_id])
            ->callAction('addUpdate', ['wolu_update_note' => 'See attached', 'wolu_attachments' => [UploadedFile::fake()->image('leak.jpg', 800, 600)]])
            ->assertHasNoFormErrors();

        $stored = WorkOrderLogUpdate::query()->sole()->wolu_attachments;
        $this->assertCount(1, $stored);
        Storage::disk(config('filament.default_filesystem_disk'))->assertExists(array_values($stored)[0]);
        $this->assertUpdateEmailedTo(['tomas@example.com'], ['tina@example.com']);
    }

    public function test_a_file_path_sent_instead_of_an_upload_is_dropped(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $workOrder = $this->workOrder();
        $this->actingAs($this->manager);

        Livewire::test(ViewWorkOrder::class, ['record' => $workOrder->wo_id])
            ->callAction('addUpdate', ['wolu_update_note' => 'See attached', 'wolu_attachments' => ['someone-elses/payslip.jpg']])
            ->assertHasNoFormErrors();

        $this->assertEmpty(WorkOrderLogUpdate::query()->sole()->wolu_attachments);
    }

    public function test_attachment_names_must_match_their_content(): void
    {
        $this->assertTrue(UpdateAttachments::isAccepted('photo.JPG', 'image/jpeg'));
        $this->assertTrue(UpdateAttachments::isAccepted('screen.png', 'image/png'));
        $this->assertFalse(UpdateAttachments::isAccepted('report.pdf', 'application/pdf'));
        $this->assertFalse(UpdateAttachments::isAccepted('clip.mp4', 'video/mp4'));
        $this->assertFalse(UpdateAttachments::isAccepted('clip.jpg', 'video/mp4'));
        $this->assertFalse(UpdateAttachments::isAccepted('photo.png', 'image/jpeg'));
        $this->assertFalse(UpdateAttachments::isAccepted('logo.svg', 'image/svg+xml'));
    }

    private function jpeg(): string
    {
        return UploadedFile::fake()->image('photo.jpg', 40, 40)->get();
    }

    /** Content that is recognized as a JPEG, of an exact size. */
    private function jpegOfSize(int $bytes): string
    {
        return "\xFF\xD8\xFF\xE0".str_repeat("\0", $bytes - 4);
    }
}
