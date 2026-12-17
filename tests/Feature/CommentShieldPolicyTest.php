<?php

namespace Tests\Feature;

use App\Filament\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Resources\TicketResource\RelationManagers\CommentsRelationManager;
use App\Models\Comment;
use App\Models\Priority;
use App\Models\ProblemCategory;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CommentShieldPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestSchema();
        Notification::fake();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Create standard Comment permissions
        foreach ([
            'ViewAny:Comment',
            'View:Comment',
            'Create:Comment',
            'Update:Comment',
            'Delete:Comment',
            'Restore:Comment',
            'ForceDelete:Comment',
        ] as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        $this->seed(RoleSeeder::class);
    }

    public function test_user_role_has_comment_permissions(): void
    {
        $userRole = Role::findByName('User', 'web');

        $this->assertTrue($userRole->hasPermissionTo('ViewAny:Comment'));
        $this->assertTrue($userRole->hasPermissionTo('View:Comment'));
        $this->assertTrue($userRole->hasPermissionTo('Create:Comment'));
        $this->assertTrue($userRole->hasPermissionTo('Update:Comment'));
    }

    public function test_migrated_attachment_downloads_only_through_the_action_from_private_storage(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        Storage::disk('public')->put($comment->attachments, 'lampiran lama');

        $action = TestAction::make('attachment')->table($comment);
        $manager = Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ]);
        $manager->callAction($action)
            ->assertNoFileDownloaded()
            ->assertNotified('Lampiran tidak ditemukan.');

        $this->artisan('helpdesk:privatize-comment-attachments')->assertSuccessful();
        $this->artisan('helpdesk:privatize-comment-attachments')->assertSuccessful();
        Storage::disk('public')->assertMissing($comment->attachments);
        $manager->callAction($action)
            ->assertFileDownloaded('bukti.pdf', 'lampiran lama', 'application/octet-stream');
    }

    public function test_migration_preserves_both_directories_when_the_destination_exists(): void
    {
        $path = 'comment-attachments/08-26/bukti.pdf';
        Storage::fake('public')->put($path, 'lama');
        Storage::fake('private')->put($path, 'baru');

        $this->artisan('helpdesk:privatize-comment-attachments')->assertFailed();

        $this->assertSame('lama', Storage::disk('public')->get($path));
        $this->assertSame('baru', Storage::disk('private')->get($path));
    }

    public function test_migration_leaves_the_public_tree_in_place_if_it_contains_a_symlink(): void
    {
        $public = Storage::fake('public');
        $private = Storage::fake('private');
        $public->put('other/file.txt', 'berkas terpisah');
        $public->makeDirectory('comment-attachments/08-26');
        symlink($public->path('other'), $public->path('comment-attachments/08-26/link'));

        $this->artisan('helpdesk:privatize-comment-attachments')->assertFailed();

        $this->assertTrue(is_link($public->path('comment-attachments/08-26/link')));
        $private->assertMissing('comment-attachments');
    }

    public function test_privatization_fails_while_an_inline_image_of_an_old_comment_is_still_public(): void
    {
        $ticket = $this->setUpCommentUpload();
        $public = Storage::disk('public');
        $public->put('comment-attachments/08-26/bukti.pdf', 'lampiran lama');
        $public->put('AbC123.png', 'gambar sisipan');
        $public->put('lama/foto 1.jpg', 'gambar sisipan');
        $public->put('trix.png', 'gambar sisipan');
        $public->put('tidak-dirujuk.png', 'berkas lain');

        $absolute = $this->commentWithBody($ticket, '<p>Lihat <img src="https://helpdesk-lama.example.test/storage/AbC123.png?v=1"></p>');
        $relative = $this->commentWithBody($ticket, '<a href="/storage/lama/foto%201.jpg">foto</a>');
        $trix = $this->commentWithBody($ticket, '<figure data-trix-attachment="{&quot;url&quot;:&quot;http:\/\/localhost\/storage\/trix.png&quot;}"></figure>');
        $trix->delete();
        // Berkasnya sudah tidak ada di disk publik, atau bukan berkas lokal.
        $this->commentWithBody($ticket, '<img src="/storage/sudah-hilang.png"><img src="https://cdn.example.test/gambar.png">');
        $this->commentWithBody($ticket, '<img src="/storage/../private/rahasia.png">');

        $this->artisan('helpdesk:privatize-comment-attachments')
            ->expectsOutputToContain('3 berkas sisipan di isi komentar masih terbuka di disk publik')
            ->expectsTable(['ID komentar', 'Path di disk publik'], [
                [$absolute->id, 'AbC123.png'],
                [$relative->id, 'lama/foto 1.jpg'],
                [$trix->id, 'trix.png'],
            ])
            ->assertFailed();

        // Direktori lampiran tetap dipindahkan; berkas sisipan tidak disentuh.
        Storage::disk('private')->assertExists('comment-attachments/08-26/bukti.pdf');
        $public->assertMissing('comment-attachments/08-26/bukti.pdf');
        $public->assertExists('AbC123.png');

        $public->delete(['AbC123.png', 'lama/foto 1.jpg', 'trix.png']);

        $this->artisan('helpdesk:privatize-comment-attachments')
            ->expectsOutputToContain('Tidak ada berkas sisipan komentar yang masih terbuka di disk publik.')
            ->assertSuccessful();
        $public->assertExists('tidak-dirujuk.png');
    }

    public function test_attachment_action_checks_ticket_access_even_for_the_comment_author(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        Storage::disk('private')->put($comment->attachments, 'bukti');

        $reporter = auth()->user();
        $reporter->revokePermissionTo('View:Ticket');
        $this->assertTrue($reporter->can('view', $comment));
        $this->assertFalse($reporter->can('view', $ticket));
        $this->assertAttachmentDownloadDenied($ticket, $comment);

        $this->expectException(AuthorizationException::class);
        $comment->downloadStoredAttachment();
    }

    public function test_guest_cannot_download_a_saved_attachment(): void
    {
        $comment = $this->commentWithAttachment($this->setUpCommentUpload());
        Storage::disk('private')->put($comment->attachments, 'bukti');
        auth()->logout();

        $this->expectException(AuthorizationException::class);
        $comment->downloadStoredAttachment();
    }

    public function test_ticket_owner_cannot_download_after_losing_comment_view_permission(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        Storage::disk('private')->put($comment->attachments, 'bukti');

        Role::findByName('User')->revokePermissionTo('View:Comment');
        $owner = $ticket->owner()->firstOrFail();
        $this->actingAs($owner);

        $this->assertTrue($owner->can('view', $ticket));
        $this->assertFalse($owner->can('view', $comment));
        $this->assertAttachmentDownloadDenied($ticket, $comment);

        $this->expectException(AuthorizationException::class);
        $comment->downloadStoredAttachment();
    }

    public function test_attachment_action_does_not_read_unrelated_private_files(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        $comment->update(['attachments' => 'arsip/rekap.txt']);
        Storage::disk('private')->put($comment->attachments, 'rekap');

        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])->callAction(TestAction::make('attachment')->table($comment))
            ->assertNoFileDownloaded()
            ->assertNotified('Lampiran tidak ditemukan.');
    }

    public function test_attachment_action_honors_the_destination_unit(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        Storage::disk('private')->put($comment->attachments, 'bukti');

        $staff = User::create(['name' => 'Petugas', 'email' => 'petugas@example.com', 'unit_id' => $ticket->unit_id]);
        $staff->assignRole('Staff Unit');
        $staff->givePermissionTo('View:Ticket');
        $this->actingAs($staff);
        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])->callAction(TestAction::make('attachment')->table($comment))->assertFileDownloaded('bukti.pdf', 'bukti');

        $otherUnit = Unit::create(['name' => 'Finance']);
        $staff->update(['unit_id' => $otherUnit->id]);
        $this->actingAs($staff->fresh());
        $this->assertAttachmentDownloadDenied($ticket, $comment);
    }

    public function test_edit_keeps_the_private_attachment_without_a_download_url(): void
    {
        $ticket = $this->setUpCommentUpload();
        $comment = $this->commentWithAttachment($ticket);
        Storage::disk('private')->put($comment->attachments, 'bukti');

        $manager = Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ]);
        $edit = TestAction::make('edit')->table($comment);
        $manager->mountAction($edit)
            ->assertFormFieldExists('comment', fn (RichEditor $editor): bool => ! $editor->hasFileAttachments())
            ->assertFormFieldExists('attachments', function (FileUpload $field): bool {
                $info = array_values($field->getUploadedFiles())[0];

                return $info['name'] === 'bukti.pdf' && str_starts_with($info['url'], '#')
                    && ! $field->isPreviewable() && ! $field->isDownloadable();
            })
            ->fillForm(['comment' => '<p>Diperbarui</p>'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame($comment->attachments, $comment->fresh()->attachments);

        $manager->callAction($edit, data: [
            'attachments' => [UploadedFile::fake()->createWithContent('baru.txt', 'bukti terbaru')],
        ])->assertHasNoFormErrors();
        $path = $comment->fresh()->attachments;
        $this->assertNotSame($comment->attachments, $path);
        Storage::disk('public')->assertMissing($path);
        $manager->callAction(TestAction::make('attachment')->table($comment))
            ->assertFileDownloaded(basename($path), 'bukti terbaru');

        $manager->callAction($edit, data: ['attachments' => []])->assertHasNoFormErrors();
        $this->assertNull($comment->fresh()->attachments);
        $manager->assertActionHidden(TestAction::make('attachment')->table($comment));
    }

    public function test_comment_cannot_reference_another_stored_attachment_as_an_upload(): void
    {
        $ticket = $this->setUpCommentUpload();
        $path = 'comment-attachments/08-26/lain.pdf';
        Storage::disk('private')->put($path, 'dokumen lain');

        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])
            ->callAction(TestAction::make('create')->table(), data: [
                'comment' => '<p>Bukti terlampir.</p>',
                'attachments' => [$path],
            ])
            ->assertHasFormErrors(['attachments']);
        $this->assertDatabaseCount('comments', 0);
    }

    private function commentWithBody(Ticket $ticket, string $body): Comment
    {
        return $ticket->comments()->create(['user_id' => $ticket->owner_id, 'comment' => $body]);
    }

    private function commentWithAttachment(Ticket $ticket): Comment
    {
        return $ticket->comments()->create([
            'user_id' => $ticket->owner_id,
            'comment' => 'Bukti terlampir.',
            'attachments' => 'comment-attachments/08-26/bukti.pdf',
        ]);
    }

    private function assertAttachmentDownloadDenied(Ticket $ticket, Comment $comment): void
    {
        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])
            ->assertActionHidden(TestAction::make('attachment')->table($comment))
            ->call('mountAction', 'attachment', [], ['table' => true, 'recordKey' => (string) $comment->getKey()])
            ->assertNoFileDownloaded();
    }

    public function test_comments_relation_manager_is_not_read_only_on_view_pages(): void
    {
        $relationManager = new CommentsRelationManager;
        $this->assertFalse($relationManager->isReadOnly());
    }

    public function test_pelapor_can_add_a_comment_with_an_attachment_through_the_relation_manager(): void
    {
        $ticket = $this->setUpCommentUpload();

        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])
            ->callAction(TestAction::make('create')->table(), data: [
                'comment' => '<p>Bukti terlampir.</p>',
                'attachments' => [UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf')],
            ])
            ->assertHasNoFormErrors();

        $comment = Comment::query()->where('tiket_id', $ticket->id)->first();

        $this->assertNotNull($comment);
        $this->assertSame((int) $ticket->owner_id, (int) $comment->user_id);
        $this->assertStringStartsWith('comment-attachments/', (string) $comment->attachments);
        Storage::disk('private')->assertExists($comment->attachments);
        Storage::disk('public')->assertMissing($comment->attachments);
    }

    #[TestWith(['bukti.html', 'text/html'])]
    #[TestWith(['bukti.svg', 'image/svg+xml'])]
    public function test_comment_form_rejects_unsupported_attachments(string $filename, string $mimeType): void
    {
        $ticket = $this->setUpCommentUpload();

        Livewire::test(CommentsRelationManager::class, [
            'ownerRecord' => $ticket,
            'pageClass' => ViewTicket::class,
        ])
            ->callAction(TestAction::make('create')->table(), data: [
                'comment' => '<p>Bukti terlampir.</p>',
                'attachments' => [UploadedFile::fake()->create($filename, 1, $mimeType)],
            ])
            ->assertHasFormErrors(['attachments']);

        $this->assertDatabaseCount('comments', 0);
        Storage::disk('private')->assertDirectoryEmpty('comment-attachments');
        Storage::disk('public')->assertDirectoryEmpty('comment-attachments');
    }

    private function setUpCommentUpload(): Ticket
    {
        Storage::fake('public');
        Storage::fake('private');
        Storage::fake('local');

        $user = User::create([
            'name' => 'Pelapor Unggah',
            'email' => 'pelapor-unggah@example.com',
        ]);
        $user->assignRole('User');

        $unit = Unit::create(['name' => 'IT Helpdesk']);
        $priority = Priority::create(['name' => 'Low']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create(['name' => 'Hardware', 'unit_id' => $unit->id]);
        $ticket = Ticket::create([
            'unit_id' => $unit->id,
            'owner_id' => $user->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Komputer Rusak',
            'description' => 'Test Ticket',
        ]);

        // The schema seeds only Comment permissions; viewing the ticket is a
        // precondition of the "Tambah Komentar" action.
        Permission::firstOrCreate(['name' => 'View:Ticket', 'guard_name' => 'web']);
        $user->givePermissionTo('View:Ticket');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $this->actingAs($user);

        return $ticket;
    }

    public function test_pelapor_user_can_create_and_view_comment(): void
    {
        $user = User::create([
            'name' => 'Pelapor User',
            'email' => 'pelapor@example.com',
        ]);
        $user->assignRole('User');

        $this->assertTrue($user->can('create', Comment::class));
        $this->assertTrue($user->can('viewAny', Comment::class));

        $unit = Unit::create(['name' => 'IT Helpdesk']);
        $priority = Priority::create(['name' => 'Low']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create(['name' => 'Hardware', 'unit_id' => $unit->id]);

        $ticket = Ticket::create([
            'unit_id' => $unit->id,
            'owner_id' => $user->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Komputer Rusak',
            'description' => 'Test Ticket',
        ]);

        $comment = Comment::create([
            'tiket_id' => $ticket->id,
            'user_id' => $user->id,
            'comment' => 'Komentar dari pelapor',
        ]);

        $this->assertTrue($user->can('view', $comment));
        $this->assertTrue($user->can('update', $comment));
    }

    public function test_user_cannot_update_other_users_comment(): void
    {
        $author = User::create([
            'name' => 'Author User',
            'email' => 'author@example.com',
        ]);
        $author->assignRole('User');

        $otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other@example.com',
        ]);
        $otherUser->assignRole('User');

        $unit = Unit::create(['name' => 'IT Helpdesk']);
        $priority = Priority::create(['name' => 'Low']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create(['name' => 'Hardware', 'unit_id' => $unit->id]);

        $ticket = Ticket::create([
            'unit_id' => $unit->id,
            'owner_id' => $author->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Komputer Rusak',
            'description' => 'Test Ticket',
        ]);

        $comment = Comment::create([
            'tiket_id' => $ticket->id,
            'user_id' => $author->id,
            'comment' => 'Komentar author',
        ]);

        $this->assertFalse($otherUser->can('update', $comment));
    }

    public function test_user_without_permission_cannot_create_comment(): void
    {
        $userWithoutRole = User::create([
            'name' => 'No Role User',
            'email' => 'norole@example.com',
        ]);
        // Akun baru otomatis mendapat role 'User'; dilepas untuk menguji akun tanpa hak.
        $userWithoutRole->syncRoles([]);

        $this->assertFalse($userWithoutRole->can('create', Comment::class));
    }

    public function test_bulk_replicate_and_reorder_are_closed_even_with_the_old_permission_rows(): void
    {
        $masterAdmin = User::create(['name' => 'Master', 'email' => 'master-bulk@example.com']);
        $masterAdmin->assignRole('Master Admin');
        // Baris lama yang mungkin masih ada di database; sudah tidak diperiksa.
        foreach (['DeleteAny', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'] as $prefix) {
            Role::findByName('Master Admin', 'web')->givePermissionTo(Permission::create(['name' => $prefix.':Comment', 'guard_name' => 'web']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['deleteAny', 'forceDeleteAny', 'restoreAny', 'reorder'] as $ability) {
            $this->assertFalse($masterAdmin->can($ability, Comment::class), $ability);
        }
        $this->assertFalse($masterAdmin->can('replicate', new Comment));
        $this->assertTrue($masterAdmin->can('create', Comment::class));
    }

    public function test_only_destination_admin_can_moderate_another_users_comment(): void
    {
        $author = User::create([
            'name' => 'Author User',
            'email' => 'author2@example.com',
        ]);
        $author->assignRole('User');

        $admin = User::create([
            'name' => 'Admin Unit User',
            'email' => 'admin@example.com',
        ]);
        $admin->assignRole('Admin Unit');

        $unit = Unit::create(['name' => 'IT Helpdesk']);
        $admin->forceFill(['unit_id' => $unit->id])->save();
        $staff = User::create([
            'unit_id' => $unit->id,
            'name' => 'IT Staff',
            'email' => 'it.staff@example.com',
        ]);
        $staff->assignRole('Staff Unit');

        $otherUnit = Unit::create(['name' => 'Finance']);
        $unrelatedAdmin = User::create([
            'unit_id' => $otherUnit->id,
            'name' => 'Finance Admin',
            'email' => 'finance.admin@example.com',
        ]);
        $unrelatedAdmin->assignRole('Admin Unit');

        $priority = Priority::create(['name' => 'Low']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create(['name' => 'Hardware', 'unit_id' => $unit->id]);

        $ticket = Ticket::create([
            'unit_id' => $unit->id,
            'owner_id' => $author->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Komputer Rusak',
            'description' => 'Test Ticket',
        ]);

        $comment = Comment::create([
            'tiket_id' => $ticket->id,
            'user_id' => $author->id,
            'comment' => 'Komentar author',
        ]);

        $this->assertTrue($admin->can('update', $comment));
        $this->assertTrue($admin->can('delete', $comment));
        $this->assertFalse($staff->can('update', $comment));
        $this->assertFalse($staff->can('delete', $comment));
        $this->assertFalse($unrelatedAdmin->can('update', $comment));
        $this->assertFalse($unrelatedAdmin->can('delete', $comment));
    }

    public function test_cross_unit_sender_cannot_moderate_destination_comment(): void
    {
        $origin = Unit::create(['name' => 'Finance']);
        $destination = Unit::create(['name' => 'IT']);
        $sourceAdmin = User::create([
            'unit_id' => $origin->id,
            'name' => 'Finance Sender Admin',
            'email' => 'finance.sender@example.com',
        ]);
        $sourceAdmin->assignRole('Admin Unit');
        $destinationStaff = User::create([
            'unit_id' => $destination->id,
            'name' => 'IT Destination Staff',
            'email' => 'it.destination@example.com',
        ]);
        $destinationStaff->assignRole('Staff Unit');

        $priority = Priority::create(['name' => 'Medium']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create([
            'name' => 'Email',
            'unit_id' => $destination->id,
        ]);
        $ticket = Ticket::create([
            'unit_id' => $destination->id,
            'owner_id' => $sourceAdmin->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Email Finance',
            'description' => 'Tiket dikirim ke unit IT.',
        ]);
        $comment = Comment::create([
            'tiket_id' => $ticket->id,
            'user_id' => $destinationStaff->id,
            'comment' => 'Sedang kami proses.',
        ]);

        $this->assertTrue($sourceAdmin->can('view', $comment));
        $this->assertFalse($sourceAdmin->can('update', $comment));
        $this->assertFalse($sourceAdmin->can('delete', $comment));
        $this->assertTrue($destinationStaff->can('update', $comment));
    }

    public function test_soft_deleted_comment_cannot_be_viewed_or_mutated_by_owner_or_destination_admin(): void
    {
        $origin = Unit::create(['name' => 'Finance']);
        $destination = Unit::create(['name' => 'IT']);
        $owner = User::create([
            'unit_id' => $origin->id,
            'name' => 'Finance Ticket Owner',
            'email' => 'finance.owner@example.com',
        ]);
        $owner->assignRole('Admin Unit');
        $destinationAdmin = User::create([
            'unit_id' => $destination->id,
            'name' => 'IT Destination Admin',
            'email' => 'it.admin@example.com',
        ]);
        $destinationAdmin->assignRole('Admin Unit');

        $priority = Priority::create(['name' => 'High']);
        $status = TicketStatus::create(['name' => 'Open']);
        $category = ProblemCategory::create([
            'name' => 'Access',
            'unit_id' => $destination->id,
        ]);
        $ticket = Ticket::create([
            'unit_id' => $destination->id,
            'owner_id' => $owner->id,
            'problem_category_id' => $category->id,
            'priority_id' => $priority->id,
            'ticket_statuses_id' => $status->id,
            'title' => 'Akses aplikasi Finance',
            'description' => 'Tiket lintas unit untuk menguji komentar soft-delete.',
        ]);
        $comment = Comment::create([
            'tiket_id' => $ticket->id,
            'user_id' => $owner->id,
            'comment' => 'Komentar dari pemilik tiket.',
        ]);

        foreach ([$owner, $destinationAdmin] as $user) {
            $this->assertTrue($user->can('view', $comment));
            $this->assertTrue($user->can('update', $comment));
            $this->assertTrue($user->can('delete', $comment));
        }

        $comment->delete();
        $deletedComment = Comment::withTrashed()->findOrFail($comment->id);

        $this->assertTrue($deletedComment->trashed());

        foreach ([$owner, $destinationAdmin] as $user) {
            $this->assertFalse($user->can('view', $deletedComment));
            $this->assertFalse($user->can('update', $deletedComment));
            $this->assertFalse($user->can('delete', $deletedComment));
        }
    }

    private function createTestSchema(): void
    {
        foreach ([
            'ticket_histories',
            'comments',
            'tickets',
            'problem_categories',
            'units',
            'priorities',
            'ticket_statuses',
            'model_has_permissions',
            'role_has_permissions',
            'model_has_roles',
            'permissions',
            'roles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('email_verified_via')->nullable();
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
            $table->string('identity')->nullable();
            $table->string('phone', 20)->nullable()->unique();
            $table->string('phone_normalized', 20)->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('ticket_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('priorities', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('problem_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('unit_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('problem_category_responsibles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('problem_category_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('priority_id');
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('reporter_unit_id')->nullable();
            $table->string('reporter_job_title', 150)->nullable();
            $table->unsignedBigInteger('reporter_business_entity_id')->nullable();
            $table->unsignedBigInteger('problem_category_id');
            $table->string('title');
            $table->text('description');
            $table->json('supporting_attachments')->nullable();
            $table->unsignedBigInteger('business_entities_id')->nullable();
            $table->unsignedBigInteger('ticket_statuses_id');
            $table->unsignedBigInteger('responsible_id')->nullable();
            $table->timestamps();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('solved_at')->nullable();
            $table->softDeletes();
        });

        Schema::create('ticket_histories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('ticket_statuses_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tiket_id');
            $table->unsignedBigInteger('user_id');
            $table->text('comment');
            $table->string('attachments')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
