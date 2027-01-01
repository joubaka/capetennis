<?php

namespace Tests\Feature;

use App\Models\HostingEnquiry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HostingEnquiryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        foreach ([
            '2013_01_01_000000_create_base_schema_for_testing.php',
            '2026_12_15_120000_add_calendar_region_to_events.php',
            '2026_12_15_130000_create_calendar_regions.php',
            '2027_01_01_130000_create_hosting_enquiries_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::table('category_event_registrations', fn ($table) => $table->softDeletes());
        Schema::create('event_mail_issues', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('read_at')->nullable();
        });
        Schema::create('site_settings', function ($table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Mail::fake();
    }

    private function form(): array
    {
        $token = $this->get(route('hosting-enquiries.create'))->assertOk()->viewData('submissionToken');

        return [
            'submission_token' => $token, 'contact_name' => 'Local Coach', 'email' => 'coach?team@example.test',
            'region' => 'Outside calendar regions', 'town' => 'Local Town', 'event_type' => 'CTR',
            'details' => '<script>test()</script>', 'status' => 'closed',
        ];
    }

    public function test_guest_enquiry_is_private_and_duplicate_posts_are_safe(): void
    {
        $form = $this->form();
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('hosting-enquiries.store'), $form)->assertRedirect(route('hosting-enquiries.create'))->assertSessionHas('hosting_enquiry_success');
        }
        $enquiry = HostingEnquiry::sole();
        $this->assertSame('new', $enquiry->status);
        $this->assertSame('Outside calendar regions', $enquiry->region);
        $this->get(route('hosting-enquiries.index'))->assertRedirect();
        $this->patch(route('hosting-enquiries.update', $enquiry), ['status' => 'closed'])->assertRedirect();
        $this->assertSame('new', $enquiry->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_invalid_or_automated_submissions_do_not_create_enquiries(): void
    {
        $form = $this->form();
        $this->from(route('hosting-enquiries.create'))->post(route('hosting-enquiries.store'), [
            'region' => ['invalid'], 'email' => 'invalid', 'event_type' => 'Invalid', 'phone' => 'invalid',
        ] + $form)->assertSessionHasErrors(['region', 'email', 'event_type', 'phone']);
        $this->get(route('hosting-enquiries.create'))->assertOk();
        $this->post(route('hosting-enquiries.store'), ['website' => 'spam'] + $form)->assertSessionHasErrors('website');
        $this->post(route('hosting-enquiries.store'), ['submission_token' => (string) Str::uuid()] + $form)->assertSessionHasErrors('submission_token');
        $this->assertDatabaseCount('hosting_enquiries', 0);
    }

    public function test_only_super_users_can_review_and_filter_enquiries(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post(route('hosting-enquiries.store'), ['event_type' => 'Other'] + $this->form())->assertSessionHas('hosting_enquiry_success');
        $enquiry = HostingEnquiry::sole();
        $index = route('hosting-enquiries.index');
        $update = route('hosting-enquiries.update', $enquiry);
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get($index)->assertForbidden();
        $this->patch($update, ['status' => 'closed'])->assertForbidden();
        $this->assertSame('new', $enquiry->fresh()->status);

        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'))->get($index)
            ->assertOk()->assertSee('mailto:coach%3Fteam@example.test', false)->assertSee($enquiry->email)->assertSee($enquiry->details)->assertDontSee($enquiry->details, false);
        $this->patch($update, ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->patch($update, ['status' => 'contacted', 'email' => 'changed@example.test'])->assertSessionHas('success');
        $this->assertSame('contacted', $enquiry->fresh()->status);
        $this->assertSame($enquiry->email, $enquiry->fresh()->email);
        $this->get($index.'?status=new')->assertOk()->assertDontSee($enquiry->email);
        $this->get($index.'?status=contacted')->assertOk()->assertSee($enquiry->email);
    }
}
