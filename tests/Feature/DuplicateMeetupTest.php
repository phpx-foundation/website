<?php

namespace Tests\Feature;

use App\Actions\GenerateOpenGraphImage;
use App\Enums\GroupRole;
use App\Filament\Resources\MeetupResource;
use App\Filament\Resources\MeetupResource\Pages\CreateMeetup;
use App\Filament\Resources\MeetupResource\Pages\EditMeetup;
use App\Filament\Resources\MeetupResource\Pages\ListMeetups;
use App\Models\Group;
use App\Models\Meetup;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class DuplicateMeetupTest extends TestCase
{
	use RefreshDatabase;
	
	protected Group $group;
	
	protected Meetup $meetup;
	
	protected function setUp(): void
	{
		parent::setUp();
		
		// Frozen in UTC: on Carbon 3.11, a test clock in another timezone makes saved datetime strings parse in that timezone.
		$this->travelTo(Date::parse('2026-09-01 12:00', 'America/New_York')->utc());
		
		$this->group = Group::factory()->create(['timezone' => 'America/New_York']);
		app()->instance(Group::class, $this->group);
		app()->instance("group:{$this->group->domain}", $this->group);
		
		$user = User::factory()->create();
		$user->joinGroup($this->group, role: GroupRole::Admin);
		$this->actingAs($user);
		
		$this->meetup = Meetup::factory()->for($this->group)->create([
			'location' => 'Original Location',
			'capacity' => 42,
			'description' => 'Original description',
			'external_rsvp_url' => 'https://example.com/rsvp',
		]);
		$this->setMeetupLocalTimes($this->meetup, '2026-10-08 18:30', '2026-10-08 20:00');
	}
	
	public function test_create_page_is_prefilled_from_the_duplicated_meetup(): void
	{
		$this->expectOpenGraphImage();
		
		$this->meetup->users()->attach(User::factory()->create());
		Storage::fake('public')->put('og/custom/original.png', 'image');
		$this->meetup->update(['custom_open_graph_image' => 'og/custom/original.png']);
		
		$component = $this->duplicateMeetup($this->meetup)
			->assertSee('Copied from the Oct 8th meetup. Check description and dates before saving.')
			->assertFormSet([
				'group_id' => $this->group->getKey(),
				'location' => 'Original Location',
				'capacity' => 42,
				'description' => 'Original description',
				'external_rsvp_url' => null,
			]);
		
		$this->assertSame('2026-11-08 18:30:00', $component->get('data.starts_at'));
		$this->assertSame('2026-11-08 20:00:00', $component->get('data.ends_at'));
		
		$component->call('create')->assertHasNoFormErrors();
		
		$duplicate = Meetup::query()->whereKeyNot($this->meetup->getKey())->sole();
		
		$this->assertSame($this->group->getKey(), $duplicate->group_id);
		$this->assertSame('Original Location', $duplicate->location);
		$this->assertSame(42, $duplicate->capacity);
		$this->assertSame('Original description', $duplicate->description);
		$this->assertNull($duplicate->external_rsvp_url, 'Each event has its own external RSVP URL');
		$this->assertSame('2026-11-08 18:30', $this->localTime($duplicate->starts_at));
		$this->assertSame('2026-11-08 20:00', $this->localTime($duplicate->ends_at));
		$this->assertSame(0, $duplicate->users()->count(), 'RSVPs must not be copied');
		$this->assertNull($duplicate->custom_open_graph_image, 'The custom Open Graph image must not be shared with the duplicate');
		$this->assertSame(1, $this->meetup->users()->count());
		
		$this->meetup->refresh();
		$this->assertSame('og/custom/original.png', $this->meetup->custom_open_graph_image);
		$this->assertSame('https://example.com/rsvp', $this->meetup->external_rsvp_url);
	}
	
	public function test_duplicating_an_older_meetup_takes_the_date_from_the_latest_meetup_and_the_rest_from_the_source(): void
	{
		$latest_meetup = Meetup::factory()->for($this->group)->create([
			'location' => 'Latest Location',
			'capacity' => 7,
			'description' => 'Latest description',
		]);
		$this->setMeetupLocalTimes($latest_meetup, '2027-01-14 17:00', '2027-01-14 19:00');
		
		$component = $this->duplicateMeetup($this->meetup)
			->assertFormSet([
				'location' => 'Original Location',
				'capacity' => 42,
				'description' => 'Original description',
			]);
		
		$this->assertSame('2027-02-14 18:30:00', $component->get('data.starts_at'));
		$this->assertSame('2027-02-14 20:00:00', $component->get('data.ends_at'));
	}
	
	public function test_duplicating_another_groups_meetup_keeps_its_group(): void
	{
		$this->expectOpenGraphImage();
		
		$this->actingAsSuperAdmin();
		
		$other_group = Group::factory()->create(['timezone' => 'America/New_York']);
		$other_meetup = Meetup::factory()->for($other_group)->create(['description' => 'Other group description']);
		$this->setMeetupLocalTimes($other_meetup, '2026-10-08 18:30', '2026-10-08 20:00');
		
		$this->duplicateMeetup($other_meetup)
			->assertFormSet([
				'group_id' => $other_group->getKey(),
				'description' => 'Other group description',
			])
			->call('create')
			->assertHasNoFormErrors();
		
		$this->assertSame(2, $other_group->meetups()->count());
		$this->assertSame(1, $this->group->meetups()->count());
	}
	
	public function test_duplicate_notice_is_kept_when_the_form_has_errors(): void
	{
		$this->duplicateMeetup($this->meetup)
			->fillForm(['description' => null])
			->call('create')
			->assertHasFormErrors(['description' => 'required'])
			->assertSee('Check description and dates before saving.');
		
		$this->assertSame(1, Meetup::query()->count());
	}
	
	public function test_duplicate_cannot_be_moved_to_a_group_the_user_cannot_update(): void
	{
		$other_group = Group::factory()->create();
		
		$this->duplicateMeetup($this->meetup)
			->fillForm(['group_id' => $other_group->getKey()])
			->call('create')
			->assertHasFormErrors(['group_id']);
		
		$this->assertSame(1, Meetup::query()->count());
	}
	
	public function test_create_page_without_duplicate_is_prefilled_with_defaults_from_the_latest_meetup(): void
	{
		$component = Livewire::test(CreateMeetup::class)
			->assertDontSee('Check description and dates before saving.')
			->assertFormSet([
				'group_id' => $this->group->getKey(),
				'location' => 'Original Location',
				'capacity' => 42,
				'description' => null,
			]);
		
		$this->assertSame('2026-11-08 18:30:00', $component->get('data.starts_at'));
		$this->assertSame('2026-11-08 20:00:00', $component->get('data.ends_at'));
	}
	
	public function test_create_page_defaults_come_from_the_meetup_with_the_latest_start_not_the_latest_created(): void
	{
		$this->setMeetupLocalTimes($this->meetup, '2026-11-18 18:30', '2026-11-18 20:00');
		
		$recently_created_earlier_meetup = Meetup::factory()->for($this->group)->create([
			'created_at' => now()->addMinute(),
			'location' => 'Older Location',
			'capacity' => 10,
		]);
		$this->setMeetupLocalTimes($recently_created_earlier_meetup, '2026-11-04 17:00', '2026-11-04 19:00');
		
		$component = Livewire::test(CreateMeetup::class)
			->assertFormSet([
				'location' => 'Original Location',
				'capacity' => 42,
			]);
		
		$this->assertSame('2026-12-18 18:30:00', $component->get('data.starts_at'));
		$this->assertSame('2026-12-18 20:00:00', $component->get('data.ends_at'));
	}
	
	public function test_create_page_defaults_ignore_deleted_meetups(): void
	{
		$deleted_meetup = Meetup::factory()->for($this->group)->create([
			'location' => 'Deleted Location',
			'capacity' => 10,
		]);
		$this->setMeetupLocalTimes($deleted_meetup, '2027-01-14 17:00', '2027-01-14 19:00');
		$deleted_meetup->delete();
		
		$component = Livewire::test(CreateMeetup::class)
			->assertFormSet([
				'location' => 'Original Location',
				'capacity' => 42,
			]);
		
		$this->assertSame('2026-11-08 18:30:00', $component->get('data.starts_at'));
	}
	
	public function test_create_page_has_empty_defaults_when_the_group_has_no_meetups(): void
	{
		$this->meetup->delete();
		
		Livewire::test(CreateMeetup::class)
			->assertFormSet([
				'location' => null,
				'capacity' => null,
				'starts_at' => null,
				'ends_at' => null,
			]);
	}
	
	public function test_create_page_ignores_unknown_duplicate_ids(): void
	{
		$this->duplicateMeetup('123')
			->assertFormSet(['description' => null])
			->assertDontSee('Check description and dates before saving.')
			->assertSuccessful();
	}
	
	public function test_create_page_ignores_array_duplicate_params(): void
	{
		Livewire::withQueryParams(['duplicate' => [(string) $this->meetup->getKey()]])
			->test(CreateMeetup::class)
			->assertFormSet(['description' => null])
			->assertDontSee('Check description and dates before saving.')
			->assertSuccessful();
	}
	
	public function test_create_page_ignores_meetups_the_user_cannot_update(): void
	{
		$other_meetup = Meetup::factory()->for(Group::factory())->create([
			'description' => 'Another group\'s description',
		]);
		
		$this->duplicateMeetup($other_meetup)
			->assertFormSet(['description' => null])
			->assertDontSee('Check description and dates before saving.')
			->assertSuccessful();
	}
	
	public function test_duplicate_action_is_available_on_the_table_and_edit_page(): void
	{
		$url = MeetupResource::getUrl('create', ['duplicate' => $this->meetup->getKey()]);
		
		Livewire::test(ListMeetups::class)
			->assertTableActionExists('duplicate')
			->assertTableActionHasUrl('duplicate', $url, $this->meetup)
			->assertTableActionHasIcon('duplicate', 'heroicon-m-square-2-stack', $this->meetup);
		
		Livewire::test(EditMeetup::class, ['record' => $this->meetup->getKey()])
			->assertActionExists('duplicate')
			->assertActionHasUrl('duplicate', $url)
			->assertActionDoesNotHaveIcon('duplicate', 'heroicon-m-square-2-stack');
	}
	
	public function test_duplicate_action_is_visible_to_super_admins_without_group_memberships(): void
	{
		$super_admin = $this->actingAsSuperAdmin();
		
		$this->assertTrue($super_admin->isSuperAdmin());
		$this->assertCount(0, $super_admin->groups);
		
		Livewire::test(ListMeetups::class)
			->assertTableActionVisible('duplicate', $this->meetup);
	}
	
	/**
	 * Under the current policy anyone who can edit a meetup can also create one, so
	 * the create ability is denied directly, leaving canReplicate() to pass on its own.
	 */
	public function test_duplicate_action_is_hidden_on_the_table_and_edit_page_when_the_user_cannot_create_meetups(): void
	{
		Gate::before(fn(User $user, string $ability) => $ability === 'create' ? false : null);
		
		$this->assertFalse(MeetupResource::canCreate());
		$this->assertTrue(MeetupResource::canReplicate($this->meetup));
		
		Livewire::test(ListMeetups::class)
			->assertTableActionHidden('duplicate', $this->meetup);
		
		Livewire::test(EditMeetup::class, ['record' => $this->meetup->getKey()])
			->assertActionHidden('duplicate');
	}
	
	/**
	 * In the panel, OrganizedByAuthenticatedUser already hides other groups' meetups from the table.
	 * Livewire::test() skips that middleware, which lets us check the per-record authorization itself.
	 */
	public function test_duplicate_action_is_hidden_on_meetups_the_user_cannot_replicate(): void
	{
		$other_admin = User::factory()->create();
		$other_admin->joinGroup(Group::factory()->create(), role: GroupRole::Admin);
		$this->actingAs($other_admin);
		
		$this->assertTrue(MeetupResource::canCreate());
		$this->assertFalse(MeetupResource::canReplicate($this->meetup));
		
		Livewire::test(ListMeetups::class)
			->assertTableActionHidden('duplicate', $this->meetup);
	}
	
	public function test_create_another_after_duplicating_falls_back_to_the_default_form(): void
	{
		$this->expectOpenGraphImage();
		
		$component = $this->duplicateMeetup($this->meetup)
			->assertFormSet(['description' => 'Original description'])
			->fillForm([
				'location' => 'Changed Location',
				'capacity' => 99,
				'starts_at' => '2026-11-12 19:00:00',
				'ends_at' => '2026-11-12 21:00:00',
			])
			->call('create', another: true)
			->assertHasNoFormErrors()
			->assertDontSee('Check description and dates before saving.')
			->assertFormSet([
				'group_id' => $this->group->getKey(),
				'location' => 'Changed Location',
				'capacity' => 99,
				'description' => null,
				'external_rsvp_url' => null,
			]);
		
		$this->assertSame(2, Meetup::query()->count());
		$this->assertSame('2026-12-12 19:00:00', $component->get('data.starts_at'), 'The duplicate just created is now the latest meetup');
		$this->assertSame('2026-12-12 21:00:00', $component->get('data.ends_at'));
	}
	
	public function test_create_another_after_duplicating_uses_the_plain_create_defaults_when_a_later_meetup_exists(): void
	{
		$this->expectOpenGraphImage();
		
		$latest_meetup = Meetup::factory()->for($this->group)->create([
			'location' => 'Latest Location',
			'capacity' => 7,
		]);
		$this->setMeetupLocalTimes($latest_meetup, '2027-01-14 17:00', '2027-01-14 19:00');
		
		$component = $this->duplicateMeetup($this->meetup)
			->fillForm([
				'location' => 'Changed Location',
				'starts_at' => '2026-11-08 18:30:00',
				'ends_at' => '2026-11-08 20:00:00',
			])
			->call('create', another: true)
			->assertHasNoFormErrors()
			->assertFormSet([
				'location' => 'Latest Location',
				'capacity' => 7,
				'description' => null,
			]);
		
		$this->assertSame(3, Meetup::query()->count());
		$this->assertSame('2027-02-14 17:00:00', $component->get('data.starts_at'), 'Same defaults as plain Create: one month after the latest meetup');
	}
	
	protected function duplicateMeetup(Meetup|string $source): Testable
	{
		$id = $source instanceof Meetup ? (string) $source->getKey() : $source;
		
		return Livewire::withQueryParams(['duplicate' => $id])->test(CreateMeetup::class);
	}
	
	protected function actingAsSuperAdmin(): User
	{
		$super_admin = User::factory()->create();
		config(['auth.super_admins' => [$super_admin->email]]);
		$this->actingAs($super_admin);
		
		return $super_admin;
	}
	
	protected function expectOpenGraphImage(): void
	{
		GenerateOpenGraphImage::mock()->shouldReceive('handle')->once()->andReturn('og.png');
	}
	
	protected function setMeetupLocalTimes(Meetup $meetup, string $starts_at, string $ends_at): void
	{
		$meetup->update([
			'starts_at' => Date::parse($starts_at, $meetup->group->timezone),
			'ends_at' => Date::parse($ends_at, $meetup->group->timezone),
		]);
	}
	
	protected function localTime(CarbonInterface $date): string
	{
		return $date->avoidMutation()->timezone($this->group->timezone)->format('Y-m-d H:i');
	}
}
