<?php

namespace App\Filament\Resources\MeetupResource\Actions;

use App\Filament\Resources\MeetupResource\Actions\Concerns\ConfiguresDuplicateAction;
use Filament\Support\Facades\FilamentIcon;
use Filament\Tables\Actions\Action;

class DuplicateTableAction extends Action
{
	use ConfiguresDuplicateAction;
	
	protected function setUp(): void
	{
		parent::setUp();
		
		$this->configureDuplicateAction();
		$this->icon(FilamentIcon::resolve('actions::replicate-action') ?? 'heroicon-m-square-2-stack');
	}
}
