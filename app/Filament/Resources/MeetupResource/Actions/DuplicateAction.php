<?php

namespace App\Filament\Resources\MeetupResource\Actions;

use App\Filament\Resources\MeetupResource\Actions\Concerns\ConfiguresDuplicateAction;
use Filament\Actions\Action;
use Filament\Support\Facades\FilamentIcon;

class DuplicateAction extends Action
{
	use ConfiguresDuplicateAction;
	
	protected function setUp(): void
	{
		parent::setUp();
		
		$this->configureDuplicateAction();
		$this->groupedIcon(FilamentIcon::resolve('actions::replicate-action.grouped') ?? 'heroicon-m-square-2-stack');
	}
}
