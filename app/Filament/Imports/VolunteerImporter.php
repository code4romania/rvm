<?php

declare(strict_types=1);

namespace App\Filament\Imports;

use App\Enum\VolunteerRole;
use App\Enum\VolunteerSpecialization;
use App\Models\City;
use App\Models\County;
use App\Models\Volunteer;
use App\Rules\ValidCNP;
use Exception;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\Select;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class VolunteerImporter extends Importer
{
    protected static ?string $model = Volunteer::class;

    public Collection $cities;

    public Collection $counties;

    public function __construct(
        protected Import $import,
        protected array $columnMap,
        protected array $options,
    ) {
        $this->cities = City::query()
            ->toBase()
            ->get()
            ->map(function ($city) {
                $city->name = Str::slug($city->name);

                return $city;
            })
            ->groupBy('county_id');
        $this->counties = County::query()
            ->toBase()
            ->get()
            ->map(function ($county) {
                $county->name = Str::slug($county->name);

                return $county;
            })
            ->pluck('id', 'name');
        parent::__construct($import, $columnMap, $options);
    }

    public static function getOptionsFormComponents(): array
    {
        return [
            Select::make('organisation_id')
                ->relationship('organisation', 'name')
                ->placeholder('–')
                ->label(__('volunteer.field.organisation'))
                ->hidden(fn () => auth()->user()->belongsToOrganisation())
                ->required(),
        ];
    }

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('first_name')
                ->exampleHeader(__('volunteer.field.first_name'))
                ->requiredMapping()
                ->rules(['required', 'max:200']),
            ImportColumn::make('last_name')
                ->exampleHeader(__('volunteer.field.last_name'))
                ->requiredMapping()
                ->rules(['required', 'max:200']),
            ImportColumn::make('role')
                ->exampleHeader(__('volunteer.field.role'))
                ->requiredMapping()
                ->enum(VolunteerRole::class)
                ->example(fn (): array => collect(VolunteerRole::cases())->map(fn ($case) => $case->getLabel())->all())
                ->rules(['required', 'max:200']),
            ImportColumn::make('email')
                ->exampleHeader(__('volunteer.field.email'))
                ->rules(['required', 'email', 'max:200']),
            ImportColumn::make('phone')
                ->exampleHeader(__('volunteer.field.phone'))
                ->rules(['nullable', 'max:14']),
            ImportColumn::make('cnp')
                ->exampleHeader(__('volunteer.field.cnp'))
                ->rules(['nullable', 'max:13', Rule::unique('volunteers', 'cnp'), new ValidCNP]),
            ImportColumn::make('county_id')
                ->exampleHeader(__('general.county'))
                ->rules(['required', 'max:200']),
            ImportColumn::make('city_id')
                ->exampleHeader(__('general.city'))
                ->rules(['required', 'max:200']),
            ImportColumn::make('specializations')
                ->exampleHeader(__('volunteer.field.specializations'))
                ->requiredMapping()
                ->enum(VolunteerSpecialization::class)
                ->example(fn (): array => collect(VolunteerSpecialization::cases())->map(fn ($case) => $case->getLabel())->all())
                ->multiple()
                ->rules(['required']),
            ImportColumn::make('has_first_aid_accreditation')
                ->exampleHeader(__('volunteer.field.has_first_aid_accreditation'))
                ->requiredMapping()
                ->boolean()
                ->example(['1', '0'])
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('language')
                ->exampleHeader(__('volunteer.field.language'))
                ->rules(['max:200']),
        ];
    }

    public function resolveRecord(): Volunteer
    {
        $record = new Volunteer();
        $record->organisation_id = $this->options['organisation_id'];

        $this->data['role'] = $this->mapRole($this->data['role']);
        $this->data['role'] ?? throw new RowImportFailedException(__('filament-actions::import.failure_csv.errors.wrong_role'));

        $countyName = Str::slug($this->data['county_id']);
        $this->data['county_id'] = $this->counties->get($countyName, function () {
            throw new RowImportFailedException(__('filament-actions::import.failure_csv.errors.import_county'));
        });

        $citiesInCounty = $this->cities[$this->data['county_id']];
        $cityName = Str::slug($this->data['city_id']);
        $city = Arr::first($citiesInCounty, function ($value) use ($cityName) {
            return $value->name == $cityName;
        });
        if (! $city) {
            throw new RowImportFailedException(__('filament-actions::import.failure_csv.errors.import_city'));
        }
        $this->data['city_id'] = $city->id;

        foreach ($this->data['specializations'] as &$specialization) {
            $original = $specialization;
            $specialization = $this->mapSpecializations($specialization);
            $specialization ?? throw new RowImportFailedException(__('filament-actions::import.failure_csv.errors.wrong_specialization', ['specialization' => $original]));
        }


        return $record;
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = trans_choice('filament-actions::import.notifications.completed.body.succesful_rows', Number::format($import->successful_rows), ['count' => Number::format($import->successful_rows)]);

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= trans_choice('filament-actions::import.notifications.completed.body.failed_rows', $failedRowsCount, ['count' => Number::format($failedRowsCount)]);
        }

        return $body;
    }

    private function mapSpecializations(string $specialization): VolunteerSpecialization|null
    {
        $normalized = Str::slug($specialization);

        return match ($normalized) {
            'prim-ajutor' => VolunteerSpecialization::first_aid,
            'search-rescue' => VolunteerSpecialization::search_rescue,
            'brancardier' => VolunteerSpecialization::stretcher_bearer,
            'bucatar' => VolunteerSpecialization::cook,
            'asistent-social' => VolunteerSpecialization::social_worker,
            'mhpss' => VolunteerSpecialization::mhpss,
            'traducator' => VolunteerSpecialization::translator,
            default => null,
        };
    }

    private function mapRole(string $role): string|null
    {
        $normalized = Str::slug($role);

        return match ($normalized) {
            'voluntar' => VolunteerRole::volunteer->value,
            'coordonator-voluntari' => VolunteerRole::coordinator->value,
            'altul' => VolunteerRole::other->value,
            default => null,
        };
    }
}
