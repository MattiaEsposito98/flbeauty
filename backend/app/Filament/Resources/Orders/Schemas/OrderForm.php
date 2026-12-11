<?php

namespace App\Filament\Resources\Orders\Schemas;

use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\User;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class OrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            // Il form radice di Filament è a 2 colonne: senza questo, l'intero
            // layout finirebbe compresso dentro una sola metà della pagina.
            ->columns(['default' => 1, 'lg' => 3])
            ->components([
                Group::make([
                    Section::make('Cliente')
                        ->compact()
                        ->columns(2)
                        ->schema([
                            TextInput::make('customer_name')
                                ->label('Nome e cognome')
                                ->required()
                                ->maxLength(255),
                            TextInput::make('customer_email')
                                ->label('Email')
                                ->email()
                                ->required()
                                ->maxLength(255)
                                ->live(onBlur: true)
                                ->helperText(fn (callable $get) => self::registeredEmailHint($get))
                                // Un ospite non può avere l'email di un cliente registrato:
                                // l'ordine va collegato al suo account, altrimenti non lo vede.
                                ->rule(fn (callable $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    $owner = self::customerWithEmail($value);

                                    if ($owner && blank($get('user_id'))) {
                                        $fail("Questa email appartiene al cliente registrato {$owner->name}: selezionalo in \"Account registrato\" invece di creare l'ordine come ospite.");
                                    }
                                }),
                            TextInput::make('customer_phone')
                                ->label('Telefono')
                                ->tel()
                                ->helperText('Serve per inviare il riepilogo su WhatsApp.'),
                            Select::make('user_id')
                                ->label('Account registrato')
                                ->relationship('user', 'name', fn ($query) => $query->where('is_admin', false))
                                ->searchable(['name', 'username', 'email'])
                                ->preload()
                                ->placeholder('Ordine da ospite')
                                ->helperText('Lascia vuoto per un ospite. Scegliendo un cliente registrato, i suoi dati si compilano da soli.')
                                ->live()
                                ->afterStateUpdated(function ($state, callable $set) {
                                    $user = User::with('defaultAddress.comune')->find($state);

                                    if (! $user) {
                                        return;
                                    }

                                    $address = $user->defaultAddress;

                                    $set('customer_name', $user->name);
                                    $set('customer_email', $user->email);
                                    $set('customer_phone', $address?->phone);
                                    $set('shipping_address_line', $address?->address_line);
                                    $set('shipping_postal_code', $address?->postal_code);
                                    $set('shipping_city', $address?->comune?->name);
                                    $set('shipping_province', $address?->province);
                                }),
                        ]),

                    Section::make('Indirizzo di spedizione')
                        ->compact()
                        ->columns(6)
                        ->schema([
                            TextInput::make('shipping_address_line')
                                ->label('Via e civico')
                                ->maxLength(255)
                                ->columnSpan(6),
                            TextInput::make('shipping_postal_code')
                                ->label('CAP')
                                ->maxLength(10)
                                ->columnSpan(2),
                            TextInput::make('shipping_city')
                                ->label('Comune')
                                ->maxLength(255)
                                ->columnSpan(3),
                            TextInput::make('shipping_province')
                                ->label('Prov.')
                                ->maxLength(5)
                                ->columnSpan(1),
                        ]),

                    Section::make('Articoli ordinati')
                        ->compact()
                        ->schema([
                            Repeater::make('items')
                                ->hiddenLabel()
                                ->relationship()
                                ->live()
                                ->columns(8)
                                ->schema([
                                    Select::make('product_id')
                                        ->label('Prodotto')
                                        ->relationship('product', 'name')
                                        // Disponibilità accanto al nome; gli esauriti non si
                                        // possono scegliere (a meno che siano già nella riga).
                                        ->getOptionLabelFromRecordUsing(fn (Product $record) => $record->name.' · '
                                            .($record->stock > 0 ? $record->stock.' disponibili' : 'esaurito'))
                                        ->disableOptionWhen(fn ($value, $state) => (string) $value !== (string) $state
                                            && (self::stockMap()[$value] ?? 0) <= 0)
                                        ->searchable()
                                        ->preload()
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function ($state, callable $set) {
                                            $set('product_variant_id', null);
                                            $set('unit_price', Product::find($state)?->price ?? 0);
                                        })
                                        ->columnSpan(3),
                                    Select::make('product_variant_id')
                                        ->label(fn (callable $get) => Product::find($get('product_id'))?->variant_label ?: 'Variante')
                                        ->options(fn (callable $get) => self::variantOptions($get('product_id')))
                                        // Le esaurite si vedono ma non si possono scegliere (a meno che siano già nella riga).
                                        ->disableOptionWhen(fn ($value, $state) => (string) $value !== (string) $state
                                            && (self::variantStockMap()[$value] ?? 0) <= 0)
                                        ->visible(fn (callable $get) => self::productHasVariants($get('product_id')))
                                        ->required(fn (callable $get) => self::productHasVariants($get('product_id')))
                                        ->native(false)
                                        ->live()
                                        ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                            $variant = ProductVariant::find($state);
                                            $set('unit_price', $variant?->effective_price ?? Product::find($get('product_id'))?->price ?? 0);
                                        })
                                        ->columnSpan(2),
                                    TextInput::make('quantity')
                                        ->label('Qtà')
                                        ->numeric()
                                        ->default(1)
                                        ->minValue(1)
                                        ->required()
                                        ->live(onBlur: true)
                                        ->helperText(fn (callable $get, $livewire) => self::availabilityHint($get, $livewire))
                                        ->rule(fn (callable $get, $livewire) => function (string $attribute, $value, \Closure $fail) use ($get, $livewire) {
                                            $check = self::availabilityCheck($get, $livewire);

                                            if ($check && $check['requested'] > $check['available']) {
                                                $fail("Disponibili solo {$check['available']} pezzi (richiesti {$check['requested']} in totale).");
                                            }
                                        })
                                        ->columnSpan(1),
                                    TextInput::make('unit_price')
                                        ->label('Prezzo unitario')
                                        ->numeric()
                                        ->prefix('€')
                                        ->required()
                                        ->live()
                                        ->columnSpan(2),
                                ])
                                ->addActionLabel('Aggiungi prodotto')
                                ->defaultItems(1)
                                ->itemLabel(fn (array $state): ?string => filled($state['product_id'] ?? null)
                                    ? Product::find($state['product_id'])?->name
                                        .(filled($state['product_variant_id'] ?? null) ? ' – '.ProductVariant::find($state['product_variant_id'])?->name : '')
                                    : null),
                        ]),

                    // Qui e non a destra: nella colonna laterale allungava la pagina
                    // e spingeva i pulsanti in fondo.
                    Section::make('Spedizione e tracking')
                        ->compact()
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            Select::make('shipping_rate_id')
                                ->label('Metodo')
                                ->relationship('shippingRate', 'name', fn ($query) => $query->where('is_active', true))
                                ->searchable()
                                ->preload()
                                ->placeholder('Nessuna spedizione')
                                ->live()
                                ->afterStateUpdated(function ($state, callable $set) {
                                    $set('shipping_cost', ShippingRate::find($state)?->price ?? 0);
                                }),
                            TextInput::make('shipping_cost')
                                ->label('Costo spedizione')
                                ->numeric()
                                ->prefix('€')
                                ->default(0)
                                ->required()
                                ->live(),
                            Select::make('carrier')
                                ->label('Corriere')
                                ->options(array_combine(Order::CARRIERS, Order::CARRIERS))
                                ->placeholder('Nessuno')
                                ->native(false)
                                ->live()
                                // Poste Italiane già selezionato: nei nuovi ordini (default) e
                                // negli ordini arrivati dal sito, che nascono senza corriere.
                                ->default(Order::DEFAULT_CARRIER)
                                ->afterStateHydrated(function ($component, $state) {
                                    if (blank($state)) {
                                        $component->state(Order::DEFAULT_CARRIER);
                                    }
                                })
                                ->helperText('Con Poste Italiane o SDA il link di tracking si crea da solo dal numero.'),
                            TextInput::make('tracking_number')
                                ->label('Numero di tracking')
                                ->maxLength(255)
                                ->live(onBlur: true)
                                ->helperText('Visibile al cliente nella pagina dell\'ordine e inviato via email quando l\'ordine è evaso.'),
                            TextInput::make('tracking_url')
                                ->label('Link tracking')
                                ->url()
                                ->maxLength(2048)
                                ->placeholder(fn (callable $get) => filled($get('tracking_number')) && isset(Order::CARRIER_TRACKING_URLS[$get('carrier')])
                                    ? 'Automatico: pagina Poste della spedizione '.$get('tracking_number')
                                    : 'https://...')
                                ->helperText('Per Poste/SDA lascialo vuoto: il cliente riceve il link diretto alla spedizione. Compilalo solo per altri corrieri o per un link diverso.')
                                ->columnSpanFull(),
                        ]),
                    Section::make('Cronologia modifiche')
                        ->compact()
                        ->visibleOn('edit')
                        ->hidden(fn (?Order $record) => ! $record || $record->events()->doesntExist())
                        ->schema([
                            Placeholder::make('events_timeline')
                                ->hiddenLabel()
                                ->content(fn (?Order $record) => self::timelineHtml($record)),
                        ]),
                ])->columnSpan(['lg' => 2]),

                Group::make([
                    // In cima alla colonna perché è il campo che si cambia più spesso.
                    Section::make('Stato e note')
                        ->compact()
                        ->schema([
                            Select::make('status')
                                ->label('Stato ordine')
                                ->options([
                                    'nuovo' => 'In attesa di pagamento',
                                    'in_lavorazione' => 'In lavorazione · pagato',
                                    'evaso' => 'Evaso · spedito',
                                    'annullato' => 'Annullato',
                                ])
                                ->default('nuovo')
                                ->required()
                                ->native(false)
                                ->helperText('I pezzi restano scalati dal magazzino finché l\'ordine non è annullato: annullandolo tornano disponibili, riattivandolo vengono riscalati.'),
                            Select::make('discount_id')
                                ->label('Codice sconto')
                                // I codici validi per tutti, più il codice di benvenuto del cliente scelto in «Account
                                // registrato» (solo se ancora utilizzabile). Se l'ordine ne ha già uno resta visibile
                                // e non si perde salvando.
                                ->relationship('discount', 'code', function ($query, ?\App\Models\Order $record, callable $get) {
                                    $userId = $get('user_id');

                                    return $query->where(
                                        fn ($q) => $q->where('kind', \App\Models\Discount::KIND_STANDARD)
                                            ->when($record?->discount_id, fn ($q, $id) => $q->orWhere('id', $id))
                                            ->when($userId, fn ($q) => $q->orWhere(
                                                fn ($w) => $w->usableWelcomeFor((int) $userId)
                                            ))
                                    );
                                })
                                ->searchable()
                                ->preload()
                                ->placeholder('Nessuno')
                                ->helperText(fn () => \App\Support\WelcomeDiscount::enabled()
                                    ? 'Scegliendo un cliente registrato compare anche il suo codice di benvenuto, se ancora valido.'
                                    : null)
                                // Anche a salvataggio: un codice personale vale solo per il suo cliente, una volta, entro la scadenza.
                                ->rule(fn (callable $get, ?\App\Models\Order $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                    $discount = \App\Models\Discount::find($value);

                                    if (! $discount?->isWelcome() || $record?->discount_id === $discount->id) {
                                        return;
                                    }

                                    $user = filled($get('user_id')) ? User::find($get('user_id')) : null;

                                    if ($error = $discount->errorFor($user)) {
                                        $fail($error);
                                    }
                                })
                                ->live(),
                            Textarea::make('notes')
                                ->label('Note interne')
                                ->rows(3),
                            // Solo alla creazione: non viene salvato nell'ordine (dehydrated false),
                            // lo legge CreateOrder::afterCreate().
                            Toggle::make('send_confirmation_email')
                                ->label('Invia email di conferma al cliente')
                                ->helperText('Con il riepilogo dell\'ordine, all\'email indicata sopra.')
                                ->default(true)
                                ->dehydrated(false)
                                ->visibleOn('create'),
                        ]),

                    Section::make('Riepilogo')
                        ->compact()
                        ->schema([
                            Placeholder::make('subtotal_preview')
                                ->label('Subtotale articoli')
                                ->content(fn (callable $get) => self::formatEuro(self::itemsSubtotal($get))),
                            Placeholder::make('discount_preview')
                                ->label('Sconto')
                                ->content(function (callable $get) {
                                    $discount = filled($get('discount_id')) ? \App\Models\Discount::find($get('discount_id')) : null;

                                    return $discount
                                        ? $discount->code.' · −'.self::formatEuro(self::discountAmount($get))
                                        : 'Nessuno';
                                }),
                            Placeholder::make('total_preview')
                                ->label('Totale ordine')
                                ->content(function (callable $get) {
                                    $total = max(0, self::itemsSubtotal($get) - self::discountAmount($get)) + (float) ($get('shipping_cost') ?? 0);

                                    return new HtmlString(
                                        '<span class="fl-total">'.self::formatEuro($total).'</span>'
                                    );
                                })
                                ->helperText('Articoli − sconto + spedizione. Ricalcolato al salvataggio.'),
                        ]),
                ])->columnSpan(['lg' => 1]),
            ]);
    }

    /**
     * Cliente registrato con questa email (lo staff non conta: non è un cliente).
     */
    protected static function customerWithEmail(?string $email): ?User
    {
        $user = User::findByEmail($email);

        return $user && ! $user->is_admin ? $user : null;
    }

    protected static function registeredEmailHint(callable $get): ?HtmlString
    {
        $owner = blank($get('user_id')) ? self::customerWithEmail($get('customer_email')) : null;

        return $owner
            ? new HtmlString('<span style="color: var(--danger-600)">Email del cliente registrato '.e($owner->name).': selezionalo in "Account registrato".</span>')
            : null;
    }

    /** @var array<int, int>|null */
    private static ?array $stockMap = null;

    /**
     * Magazzino di tutti i prodotti, letto una volta per richiesta (serve per
     * disattivare gli esauriti nell'elenco senza una query per opzione).
     *
     * @return array<int, int>
     */
    protected static function stockMap(): array
    {
        return self::$stockMap ??= Product::query()->pluck('stock', 'id')->map(fn ($stock) => (int) $stock)->all();
    }

    /** @var array<int, int>|null */
    private static ?array $variantStockMap = null;

    /**
     * Magazzino di tutte le varianti, letto una volta per richiesta.
     *
     * @return array<int, int>
     */
    protected static function variantStockMap(): array
    {
        return self::$variantStockMap ??= ProductVariant::query()->pluck('stock', 'id')->map(fn ($stock) => (int) $stock)->all();
    }

    protected static function productHasVariants($productId): bool
    {
        return filled($productId) && ProductVariant::where('product_id', $productId)->where('is_active', true)->exists();
    }

    /**
     * Varianti del prodotto con la disponibilità accanto al nome. Una variante nascosta compare
     * solo se è già quella della riga (altrimenti l'ordine in modifica perderebbe il nome).
     *
     * @return array<int, string>
     */
    protected static function variantOptions($productId): array
    {
        if (blank($productId)) {
            return [];
        }

        return ProductVariant::where('product_id', $productId)
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->mapWithKeys(fn (ProductVariant $variant) => [
                $variant->id => $variant->name.' · '.($variant->stock > 0 ? $variant->stock.' disponibili' : 'esaurita')
                    .($variant->is_active ? '' : ' (nascosta)'),
            ])
            ->all();
    }

    /**
     * Disponibilità della riga (prodotto, o variante se il prodotto ne ha), contando tutte le
     * righe con la stessa scorta. In modifica, i pezzi che l'ordine tiene già riservati si
     * sommano al magazzino (sono "suoi"). Stessa regola di ChecksOrderStock.
     *
     * @return array{name: string, available: int, requested: int}|null
     */
    protected static function availabilityCheck(callable $get, $livewire): ?array
    {
        $productId = $get('product_id');
        $variantId = $get('product_variant_id');

        if (blank($productId) || $get('../../status') === Order::STATUS_CANCELLED) {
            return null;
        }

        $product = Product::find($productId);

        if (! $product) {
            return null;
        }

        $variant = null;

        if (self::productHasVariants($productId)) {
            // Senza variante scelta non c'è ancora una scorta da controllare.
            if (blank($variantId)) {
                return null;
            }

            $variant = ProductVariant::find($variantId);

            if (! $variant) {
                return null;
            }
        }

        $order = $livewire->record ?? null;
        $reserved = $order instanceof Order && $order->exists && $order->reservesStock()
            ? (int) $order->items()->where('product_id', $productId)
                ->where('product_variant_id', $variant?->id)->sum('quantity')
            : 0;

        $requested = collect($get('../../items') ?? [])
            ->where('product_id', $productId)
            ->filter(fn ($item) => ($item['product_variant_id'] ?? null) == $variant?->id)
            ->sum(fn ($item) => (int) ($item['quantity'] ?? 0));

        return [
            'name' => $variant ? $product->name.' ('.$variant->name.')' : $product->name,
            'available' => ($variant ? $variant->stock : $product->stock) + $reserved,
            'requested' => $requested,
        ];
    }
    protected static function availabilityHint(callable $get, $livewire): ?HtmlString
    {
        $check = self::availabilityCheck($get, $livewire);

        if (! $check) {
            return null;
        }

        if ($check['requested'] > $check['available']) {
            return new HtmlString('<span style="color: var(--danger-600)">Disponibili solo '.$check['available'].'</span>');
        }

        return new HtmlString('Disponibili: '.$check['available']);
    }

    protected static function itemsSubtotal(callable $get): float
    {
        $items = $get('items') ?? [];

        return collect($items)->sum(
            fn ($item) => (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0)
        );
    }

    /** Sconto del codice scelto sul subtotale: stesso calcolo di Order::recalculateTotal(). */
    protected static function discountAmount(callable $get): float
    {
        $discount = filled($get('discount_id')) ? \App\Models\Discount::find($get('discount_id')) : null;

        if (! $discount || ! $discount->is_active) {
            return 0;
        }

        $subtotal = self::itemsSubtotal($get);

        return $discount->type === 'percentuale'
            ? round($subtotal * (float) $discount->value / 100, 2)
            : min((float) $discount->value, $subtotal);
    }

    protected static function formatEuro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }
    /** Elenco delle modifiche dell'ordine (cliente e admin), dalla più recente. */
    private static function timelineHtml(?Order $record): HtmlString
    {
        if (! $record) {
            return new HtmlString('');
        }

        return new HtmlString($record->events()->get()->map(function (OrderEvent $event) {
            $who = $event->actor === OrderEvent::ACTOR_CUSTOMER ? 'Cliente' : 'Admin';
            $what = $event->type === OrderEvent::TYPE_CANCELLED ? "ha annullato l'ordine" : "ha modificato l'ordine";
            $pending = $event->actor === OrderEvent::ACTOR_ADMIN && ! $event->notified_at
                ? ' <span style="color:#b45309; font-weight:600;">· cliente non ancora avvisato</span>'
                : '';
            $lines = collect($event->summary)->map(fn ($line) => '• '.e($line))->implode('<br>');

            return '<div style="padding:8px 0; border-bottom:1px solid rgba(0,0,0,.08);"><strong>'.$who.'</strong> '.$what
                .' <span style="opacity:.6;">· '.$event->created_at->timezone('Europe/Rome')->format('d/m/Y H:i').'</span>'.$pending
                .'<br><span style="font-size:.9em;">'.$lines.'</span></div>';
        })->implode(''));
    }
}
