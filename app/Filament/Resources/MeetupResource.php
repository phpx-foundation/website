<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MeetupResource\Actions;
use App\Filament\Resources\MeetupResource\Pages;
use App\Filament\Resources\MeetupResource\RelationManagers;
use App\Models\Group;
use App\Models\Meetup;
use App\Rules\CanUpdateGroup;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class MeetupResource extends Resource
{
	protected static ?string $model = Meetup::class;
	
	protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';
	
	public static function getNavigationBadge(): ?string
	{
		return Meetup::count();
	}
	
	public static function form(Form $form): Form
	{
		$group = app(Group::class);
		
		// Looked up on first use rather than when the form is built: "Create & create another"
		// builds the form before saving and only fills the defaults afterwards, so this sees the
		// meetup just created. Cached per form build, not with once(), which would outlive it.
		// Wrapped in an array so a group with no meetups (null) is cached too.
		$latest_meetup = function() use ($group, &$latest_meetup_cache): ?Meetup {
			$latest_meetup_cache ??= ['meetup' => $group->latest_meetup()->first()];
			
			return $latest_meetup_cache['meetup'];
		};
		
		return $form
			->schema([
				Forms\Components\Select::make('group_id')
					->relationship(name: 'group', titleAttribute: 'name')
					->default(fn() => $group->getKey())
					->searchable()
					->preload()
					->label('Group')
					->required()
					->rules(['required', 'exists:groups,id', new CanUpdateGroup()])
					->columnSpanFull(),
				Forms\Components\TextInput::make('location')
					->required()
					->default(fn() => $latest_meetup()?->location)
					->maxLength(255),
				Forms\Components\TextInput::make('capacity')
					->required()
					->default(fn() => $latest_meetup()?->capacity)
					->numeric()
					->minValue(0),
				Forms\Components\DateTimePicker::make('starts_at')
					->label('Start')
					->required()
					->default(fn() => $latest_meetup()?->datesForNextMeetup()['starts_at'])
					->timezone(fn(Meetup $meetup) => $meetup->group?->timezone ?? $group->timezone ?? config('app.timezone'))
					->beforeOrEqual('ends_at')
					->rules(['required', 'date']),
				Forms\Components\DateTimePicker::make('ends_at')
					->label('End')
					->required()
					->default(fn() => $latest_meetup()?->datesForNextMeetup()['ends_at'])
					->timezone(fn(Meetup $meetup) => $meetup->group?->timezone ?? $group->timezone ?? config('app.timezone'))
					->afterOrEqual('starts_at')
					->rules(['required', 'date']),
				Forms\Components\MarkdownEditor::make('description')
					->required()
					->columnSpanFull(),
				Forms\Components\FileUpload::make('custom_open_graph_image')
					->image()
					->directory('og/custom'),
				Forms\Components\TextInput::make('external_rsvp_url')
					->label('External RSVP URL')
					->columnSpanFull()
					->url()
					->helperText('If you provide an external RSVP URL (like Meetup or Eventy), we will link 
						out to that rather than accepting RSVPs on PHP×. Keep in mind that you will have to manually
						handle newsletter registrations if you use an external RSVP system.'),
			]);
	}
	
	public static function table(Table $table): Table
	{
		return $table
			->columns([
				Tables\Columns\TextColumn::make('starts_at')
					->label('Date')
					->dateTime('M jS, Y')
					->sortable(),
				Tables\Columns\TextColumn::make('ends_at')
					->dateTime()
					->sortable()
					->toggleable(isToggledHiddenByDefault: true),
				Tables\Columns\TextColumn::make('group.name')
					->sortable()
					->hidden(fn() => request()->attributes->get('group') !== null),
				Tables\Columns\TextColumn::make('location')
					->searchable(),
				Tables\Columns\TextColumn::make('capacity')
					->numeric()
					->sortable(),
				Tables\Columns\TextColumn::make('users_count')
					->label('RSVPs')
					->counts('users'),
				Tables\Columns\TextColumn::make('created_at')
					->dateTime()
					->sortable()
					->toggleable(isToggledHiddenByDefault: true),
				Tables\Columns\TextColumn::make('updated_at')
					->dateTime()
					->sortable()
					->toggleable(isToggledHiddenByDefault: true),
				Tables\Columns\TextColumn::make('deleted_at')
					->dateTime()
					->sortable()
					->toggleable(isToggledHiddenByDefault: true),
			])
			->defaultSort('starts_at', 'desc')
			->filters([])
			->actions([
				Tables\Actions\EditAction::make(),
				Actions\DuplicateTableAction::make(),
			])
			->bulkActions([
				Tables\Actions\BulkActionGroup::make([
					Tables\Actions\DeleteBulkAction::make(),
				]),
			]);
	}
	
	public static function getRelations(): array
	{
		return [
			RelationManagers\UsersRelationManager::class,
		];
	}
	
	public static function getPages(): array
	{
		return [
			'index' => Pages\ListMeetups::route('/'),
			'create' => Pages\CreateMeetup::route('/create'),
			'edit' => Pages\EditMeetup::route('/{record}/edit'),
		];
	}
}
