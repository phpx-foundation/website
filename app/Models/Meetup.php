<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Glhd\Bits\Database\HasSnowflakes;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Meetup extends Model implements Htmlable
{
	use HasSnowflakes;
	use HasFactory;
	use SoftDeletes;
	
	protected $casts = [
		'starts_at' => 'datetime',
		'ends_at' => 'datetime',
	];
	
	protected $visible = [
		'id',
		'group',
		'group_id',
		'description',
		'location',
		'capacity',
		'rsvp_url',
		'date_day',
		'date_range',
		'starts_at',
		'ends_at',
		'custom_open_graph_image',
	];
	
	protected $appends = [
		'rsvp_url',
		'date_day',
		'date_range',
	];
	
	protected static function booted()
	{
		static::saved(function(Meetup $meetup) {
			Cache::forget("group:{$meetup->group_id}:next-meetup");
			Cache::forget("group:{$meetup->group_id}:upcoming-meetups");
		});
	}
	
	public function scopeFuture(Builder $query, ?CarbonInterface $at = null): Builder
	{
		return $query->where('ends_at', '>', $at ?? now());
	}
	
	public function hasEnded(?CarbonInterface $at = null): bool
	{
		return $this->ends_at->lte($at ?? now());
	}
	
	/**
	 * Keeps this meetup's local time-of-day and duration, but moves it to one month
	 * after the group's latest meetup (past or future), whichever meetup is being duplicated.
	 * The date is never earlier than one week from now.
	 *
	 * @return array{starts_at: CarbonInterface, ends_at: CarbonInterface}
	 */
	public function datesForNextMeetup(): array
	{
		$app_timezone = config('app.timezone');
		$group_timezone = $this->group?->timezone ?? $app_timezone;
		
		$latest_meetup = $this->group?->latest_meetup ?? $this;
		
		$target_date = $latest_meetup->starts_at->avoidMutation()
			->timezone($group_timezone)
			->addMonthNoOverflow()
			->max(now()->timezone($group_timezone)->addWeek());
		
		$starts_at = $this->starts_at->avoidMutation()
			->timezone($group_timezone)
			->setDate($target_date->year, $target_date->month, $target_date->day)
			->timezone($app_timezone);
		
		return [
			'starts_at' => $starts_at,
			'ends_at' => $starts_at->avoidMutation()->addSeconds((int) $this->starts_at->diffInSeconds($this->ends_at)),
		];
	}
	
	public function group(): BelongsTo
	{
		return $this->belongsTo(Group::class);
	}
	
	public function users(): BelongsToMany
	{
		return $this->belongsToMany(User::class, 'rsvps')
			->as('rsvp')
			->withTimestamps()
			->using(Rsvp::class);
	}
	
	public function toHtml(): string
	{
		return Str::markdown($this->description);
	}
	
	public function remaining(): int
	{
		$rsvps = $this->users_count ?? $this->loadCount('users')->users_count;
		
		return max(0, $this->capacity - $rsvps);
	}
	
	public function day(): string
	{
		if (! $this->starts_at) {
			return '';
		}
		
		if (now()->isSameYear($this->starts_at)) {
			return $this->starts_at->format('M jS');
		}
		
		return $this->starts_at->format('M jS, Y');
	}
	
	public function range(): string
	{
		if (! $this->starts_at) {
			return '';
		}
		
		if ($this->starts_at->eq($this->ends_at)) {
			return $this->starts_at->format("l, F jS Y \a\\t g:ia T");
		}
		
		if ($this->starts_at->isSameDay($this->ends_at)) {
			$start = $this->starts_at->format("l, F jS Y \\f\\r\o\m g:ia");
			$end = $this->ends_at->format('g:ia T');
			
			return "{$start} to {$end}";
		}
		
		$start = $this->starts_at->format('F jS');
		$end = $this->ends_at->format('F jS Y');
		
		return "{$start}–{$end}";
	}
	
	public function externalRsvpPlatformName(): ?string
	{
		return match (true) {
			null === $this->external_rsvp_url => null,
			Str::contains($this->external_rsvp_url, 'meetup.com') => 'Meetup',
			Str::contains($this->external_rsvp_url, 'eventy.io') => 'Eventy',
			Str::contains($this->external_rsvp_url, 'guild.host') => 'Guild',
			Str::contains($this->external_rsvp_url, 'lu.ma') => 'luma',
			default => null,
		};
	}
	
	protected function startsAt(): Attribute
	{
		return Attribute::make(
			get: fn($value) => $value ? CarbonImmutable::make($value)->timezone($this->group->timezone) : null,
			set: fn($value) => $this->asDateTime($value)->timezone(config('app.timezone')),
		);
	}
	
	protected function endsAt(): Attribute
	{
		return Attribute::make(
			get: fn($value) => $value ? CarbonImmutable::make($value)->timezone($this->group->timezone) : null,
			set: fn($value) => $this->asDateTime($value)->timezone(config('app.timezone')),
		);
	}
	
	protected function openGraphImageFile(): Attribute
	{
		return Attribute::get(function() {
			$filename = "og/meetups/{$this->getKey()}.png";
			$path = storage_path("app/public/{$filename}");
			
			return file_exists($path) ? $path : null;
		});
	}
	
	protected function openGraphImageUrl(): Attribute
	{
		return Attribute::get(function() {
			if ($this->custom_open_graph_image && Storage::disk('public')->exists($this->custom_open_graph_image)) {
				return Storage::disk('public')->url($this->custom_open_graph_image);
			}

			$defaultPath = "og/meetups/{$this->getKey()}.png";
			if (Storage::disk('public')->exists($defaultPath)) {
				return Storage::disk('public')->url($defaultPath);
			}

			return $this->group->open_graph_image_url;
		});
	}
	
	protected function rsvpUrl(): Attribute
	{
		return Attribute::get(fn() => $this->group?->url("meetups/{$this->getKey()}/rsvps"));
	}
	
	protected function dateDay(): Attribute
	{
		return Attribute::get(fn() => $this->starts_at?->timezone(config('app.timezone'))->format('F jS'));
	}
	
	protected function dateRange(): Attribute
	{
		return Attribute::get(fn() => $this->range());
	}
}
