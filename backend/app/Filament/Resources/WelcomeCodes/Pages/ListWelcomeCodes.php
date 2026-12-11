<?php

namespace App\Filament\Resources\WelcomeCodes\Pages;

use App\Filament\Resources\Discounts\DiscountResource;
use App\Filament\Resources\WelcomeCodes\WelcomeCodeResource;
use App\Models\Discount;
use App\Support\WelcomeDiscount;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListWelcomeCodes extends ListRecords
{
    protected static string $resource = WelcomeCodeResource::class;

    public function getSubNavigation(): array
    {
        return DiscountResource::subNavigation();
    }

    public function getSubheading(): ?string
    {
        if (! WelcomeDiscount::enabled()) {
            return 'Codice di benvenuto DISATTIVATO: chi si registra non riceve né il codice né l\'email, e i codici '
                .'già inviati non si possono usare. Per riattivarlo: «Impostazioni».';
        }

        return "Attivo: un codice personale per ogni cliente che verifica l'email, "
            .WelcomeDiscount::percent().'% di sconto sui prodotti, valido '
            .WelcomeDiscount::days().' giorni, una sola volta.';
    }

    /** Impostazioni del codice di benvenuto: attivo/spento, percentuale, giorni di validità. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('welcomeSettings')
                ->label('Impostazioni')
                ->icon('heroicon-o-cog-6-tooth')
                ->modalHeading('Codice di benvenuto')
                ->modalDescription('Percentuale e giorni valgono per i codici creati da adesso in poi: quelli già inviati restano come sono.')
                ->modalSubmitActionLabel('Salva')
                ->fillForm(fn () => [
                    'enabled' => WelcomeDiscount::enabled(),
                    'percent' => WelcomeDiscount::percent(),
                    'days' => WelcomeDiscount::days(),
                    'expire_unused' => true,
                ])
                ->schema([
                    Toggle::make('enabled')
                        ->label('Codice di benvenuto attivo')
                        ->helperText('Spento: chi verifica l\'email non riceve né il codice né l\'email di benvenuto, e nessun codice di benvenuto vale per i nuovi ordini.')
                        ->live(),
                    TextInput::make('percent')
                        ->label('Sconto (%)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(90)
                        ->suffix('%')
                        ->required(),
                    TextInput::make('days')
                        ->label('Validità (giorni)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(365)
                        ->suffix('giorni')
                        ->required(),
                    Toggle::make('expire_unused')
                        ->label('Fai scadere subito anche i codici già inviati e non ancora usati')
                        ->helperText('Toglie anche la notifica del codice dalla campanella di quei clienti. Gli ordini già fatti con il codice tengono il loro sconto.')
                        ->visible(fn (callable $get) => ! $get('enabled')),
                ])
                ->action(function (array $data) {
                    WelcomeDiscount::saveSettings((bool) $data['enabled'], (int) $data['percent'], (int) $data['days']);

                    $expired = ! $data['enabled'] && ($data['expire_unused'] ?? false) ? WelcomeDiscount::expireUnused() : 0;

                    Notification::make()
                        ->success()
                        ->title($data['enabled'] ? 'Codice di benvenuto attivo' : 'Codice di benvenuto disattivato')
                        ->body($expired > 0 ? "{$expired} codici non ancora usati sono stati fatti scadere." : null)
                        ->send();
                }),
        ];
    }

    /** Schede per stato, con il numero di codici in ognuna. */
    public function getTabs(): array
    {
        $scopes = [
            'tutti' => ['Tutti', null, 'gray'],
            'da-usare' => ['Da usare', fn (Builder $q) => $q->unused()->where('ends_at', '>=', now()), 'info'],
            'in-scadenza' => ['In scadenza', fn (Builder $q) => $q->unused()->whereBetween('ends_at', [now(), now()->addDays(Discount::EXPIRING_DAYS)]), 'warning'],
            'usati' => ['Usati', fn (Builder $q) => $q->used(), 'success'],
            'scaduti' => ['Scaduti', fn (Builder $q) => $q->unused()->where('ends_at', '<', now()), 'gray'],
        ];

        return collect($scopes)->map(fn (array $tab) => Tab::make($tab[0])
            ->badge(($tab[1] ? $tab[1](Discount::welcome()) : Discount::welcome())->count())
            ->badgeColor($tab[2])
            ->modifyQueryUsing(fn (Builder $query) => $tab[1] ? $tab[1]($query) : $query))->all();
    }
}
