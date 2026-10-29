<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Meetup;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MeetupTest extends TestCase
{
	use RefreshDatabase;

	#[DataProvider('dateRangeProvider')]
	public function test_it_formats_a_date_range($startsAt, $endsAt, $expected)
	{
		$meetup = Meetup::factory()
			->hasGroup()
			->state([
				'starts_at' => $startsAt,
				'ends_at' => $endsAt,
			])
			->create();

		$this->assertEquals($expected, $meetup->date_range);
	}

	public static function dateRangeProvider(): array
	{
		return [
			['2025-01-01 15:00 UTC', '2025-01-01 15:00 UTC', 'Wednesday, January 1st 2025 at 10:00am EST'],
			['2025-01-01 15:00 UTC', '2025-01-01 16:00 UTC', 'Wednesday, January 1st 2025 from 10:00am to 11:00am EST'],
			['2025-01-01 15:00 UTC', '2025-01-02 16:00 UTC', 'January 1st–January 2nd 2025'],
		];
	}
	
	public function test_it_has_ended_once_its_end_time_is_reached(): void
	{
		$this->freezeTime();
		
		$meetup = Meetup::factory()
			->hasGroup()
			->state([
				'starts_at' => now()->subHours(3),
				'ends_at' => now()->addMinute(),
			])
			->create();
		
		$this->assertFalse($meetup->hasEnded());
		$this->assertTrue(Meetup::query()->future()->exists());
		
		$this->travel(1)->minutes();
		
		$this->assertTrue($meetup->hasEnded());
		$this->assertFalse(Meetup::query()->future()->exists());
	}
	
	public function test_it_can_check_whether_it_has_ended_at_a_given_time(): void
	{
		$meetup = Meetup::factory()
			->hasGroup()
			->state([
				'starts_at' => '2025-01-01 15:00 UTC',
				'ends_at' => '2025-01-01 17:00 UTC',
			])
			->create();
		
		$this->assertFalse($meetup->hasEnded(Date::parse('2025-01-01 16:59 UTC')));
		$this->assertTrue($meetup->hasEnded(Date::parse('2025-01-01 17:00 UTC')));
	}
	
	public function test_it_moves_its_next_meetup_dates_to_a_month_after_the_latest_meetup_and_keeps_its_time_of_day(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		
		$dates = $meetup->datesForNextMeetup();
		
		$this->assertSame('2026-11-08 18:30', $this->localTime($dates['starts_at']), 'Local time-of-day is kept across the DST change');
		$this->assertSame('2026-11-08 20:00', $this->localTime($dates['ends_at']));
		$this->assertSame('2026-10-08 18:30', $this->localTime($meetup->fresh()->starts_at), 'Source meetup must not be mutated');
	}
	
	public function test_its_next_meetup_dates_are_never_earlier_than_one_week_from_now(): void
	{
		$this->travelToLocalTime('2027-03-20 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		
		$dates = $meetup->datesForNextMeetup();
		
		$this->assertSame('2027-03-27 18:30', $this->localTime($dates['starts_at']));
		$this->assertSame('2027-03-27 20:00', $this->localTime($dates['ends_at']));
	}
	
	public function test_its_next_meetup_dates_are_one_week_from_now_when_a_month_after_the_latest_meetup_is_sooner(): void
	{
		$this->travelToLocalTime('2026-11-05 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		
		$this->assertSame('2026-11-12 18:30', $this->localTime($meetup->datesForNextMeetup()['starts_at']));
	}
	
	public function test_it_compares_one_week_from_now_in_the_groups_timezone(): void
	{
		$this->travelToLocalTime('2027-03-20 22:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		
		$this->assertSame('2027-03-21', now()->utc()->format('Y-m-d'), 'It is already the next day in UTC');
		$this->assertSame('2027-03-27 18:30', $this->localTime($meetup->datesForNextMeetup()['starts_at']));
	}
	
	public function test_its_next_meetup_dates_use_the_groups_latest_future_meetup(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		$this->createMeetupAtLocalTimes('2027-01-14 17:00', '2027-01-14 19:00', $meetup->group);
		
		$dates = $meetup->datesForNextMeetup();
		
		$this->assertSame('2027-02-14 18:30', $this->localTime($dates['starts_at']));
		$this->assertSame('2027-02-14 20:00', $this->localTime($dates['ends_at']));
	}
	
	public function test_its_next_meetup_dates_ignore_meetups_from_other_groups(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		$this->createMeetupAtLocalTimes('2027-06-01 18:00', '2027-06-01 20:00');
		
		$this->assertSame('2026-11-08 18:30', $this->localTime($meetup->datesForNextMeetup()['starts_at']));
	}
	
	public function test_its_next_meetup_dates_ignore_deleted_meetups(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2026-10-08 18:30', '2026-10-08 20:00');
		$this->createMeetupAtLocalTimes('2027-01-14 17:00', '2027-01-14 19:00', $meetup->group)->delete();
		
		$this->assertSame('2026-11-08 18:30', $this->localTime($meetup->datesForNextMeetup()['starts_at']));
	}
	
	public function test_its_next_meetup_dates_do_not_overflow_into_the_following_month(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2027-01-31 18:30', '2027-01-31 20:00');
		
		$this->assertSame('2027-02-28 18:30', $this->localTime($meetup->datesForNextMeetup()['starts_at']));
	}
	
	public function test_its_next_meetup_dates_preserve_duration_when_it_ends_on_a_later_day(): void
	{
		$this->travelToLocalTime('2026-09-01 12:00');
		$meetup = $this->createMeetupAtLocalTimes('2027-05-10 22:00', '2027-05-11 01:00');
		
		$dates = $meetup->datesForNextMeetup();
		
		$this->assertSame('2027-06-10 22:00', $this->localTime($dates['starts_at']));
		$this->assertSame('2027-06-11 01:00', $this->localTime($dates['ends_at']));
	}
	
	protected function travelToLocalTime(string $date): void
	{
		// Frozen in UTC: on Carbon 3.11, a test clock in another timezone makes saved datetime strings parse in that timezone.
		$this->travelTo(Date::parse($date, 'America/New_York')->utc());
	}
	
	protected function createMeetupAtLocalTimes(string $starts_at, string $ends_at, ?Group $group = null): Meetup
	{
		$group ??= Group::factory()->create(['timezone' => 'America/New_York']);
		
		return Meetup::factory()->for($group)->create([
			'starts_at' => Date::parse($starts_at, $group->timezone),
			'ends_at' => Date::parse($ends_at, $group->timezone),
		]);
	}
	
	protected function localTime(CarbonInterface $date): string
	{
		return $date->avoidMutation()->timezone('America/New_York')->format('Y-m-d H:i');
	}
}
