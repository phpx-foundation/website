<?php

namespace App\Filament\Resources\MeetupResource\Actions\Concerns;

use App\Filament\Resources\MeetupResource;
use App\Models\Meetup;

trait ConfiguresDuplicateAction
{
	public static function getDefaultName(): ?string
	{
		return 'duplicate';
	}
	
	protected function configureDuplicateAction(): void
	{
		$this->defaultColor('gray');
		$this->url(fn(Meetup $record) => MeetupResource::getUrl('create', ['duplicate' => $record->getKey()]));
		$this->authorize(fn(Meetup $record): bool => MeetupResource::canCreate() && MeetupResource::canReplicate($record));
	}
}
