<?php

namespace App\Filament\Resources\MeetupResource\Pages;

use App\Actions\GenerateOpenGraphImage;
use App\Filament\Resources\MeetupResource;
use App\Models\Meetup;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Locked;

class CreateMeetup extends CreateRecord
{
	protected static string $resource = MeetupResource::class;
	
	#[Locked]
	public ?string $duplicated_from = null;
	
	/**
	 * Only set while mounting: the ?duplicate query param belongs to the first page load,
	 * and protected properties aren't kept between Livewire requests, so "Create & create
	 * another" falls back to the default form.
	 */
	protected ?Meetup $duplicate_source = null;
	
	public function mount(): void
	{
		$this->duplicate_source = $this->resolveDuplicateSource(request()->query('duplicate'));
		
		parent::mount();
	}
	
	public function getSubheading(): ?string
	{
		if (! $this->duplicated_from) {
			return null;
		}
		
		return "Copied from the {$this->duplicated_from} meetup. Check description and dates before saving.";
	}
	
	protected function fillForm(): void
	{
		$this->callHook('beforeFill');
		
		$source = $this->duplicate_source;
		
		$this->duplicated_from = $source?->day();
		
		$this->form->fill($source ? $this->getDuplicateFormData($source) : null);
		
		$this->callHook('afterFill');
	}
	
	protected function resolveDuplicateSource(mixed $id): ?Meetup
	{
		if (! is_string($id)) {
			return null;
		}
		
		$source = static::getResource()::resolveRecordRouteBinding($id);
		
		if (! $source || ! static::getResource()::canReplicate($source)) {
			return null;
		}
		
		return $source;
	}
	
	/**
	 * Filling a form skips every field's default(), so any field added to
	 * MeetupResource::form() must also be added here. Left out on purpose:
	 * the custom Open Graph image (it often shows event-specific details, and the
	 * duplicate shouldn't share the source meetup's file) and the external RSVP URL
	 * (platforms like Meetup.com use a separate URL for every event).
	 *
	 * @return array<string, mixed>
	 */
	protected function getDuplicateFormData(Meetup $source): array
	{
		return [
			...$source->only([
				'group_id',
				'location',
				'capacity',
				'description',
			]),
			...$source->datesForNextMeetup(),
		];
	}
	
	protected function afterCreate()
	{
		GenerateOpenGraphImage::run($this->getRecord());
	}
	
	protected function mutateFormDataBeforeCreate(array $data): array
	{
		if ($group = request()->attributes->get('group')) {
			$data['group_id'] = $group->getKey();
		}
		
		return $data;
	}
}
