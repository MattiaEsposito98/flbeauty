<?php

use App\Filament\Resources\WelcomeCodes\Pages\ListWelcomeCodes;
use App\Mail\OrderChangedForAdmin;
use App\Mail\WelcomeDiscountMail;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Setting;
use App\Models\User;
use App\Support\WelcomeDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function verifiedCustomer(string $email): User
{
    $user = User::factory()->unverified()->create(['email' => $email]);
    $user->markEmailAsVerified();

    return $user->fresh();
}

function welcomeNotifications(User $user): int
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->where('data', 'like', '%"kind":"welcome"%')->count();
}

it('parte attivo con i valori di sempre: 15% per 30 giorni', function () {
    expect(WelcomeDiscount::enabled())->toBeTrue()
        ->and(WelcomeDiscount::percent())->toBe(15)
        ->and(WelcomeDiscount::days())->toBe(30)
        ->and(Setting::count())->toBe(0);
});

it('spento: chi verifica l\'email non riceve né codice, né email, né notifica', function () {
    Mail::fake();
    WelcomeDiscount::saveSettings(false, 15, 30);

    $user = verifiedCustomer('nuova@example.test');

    expect(Discount::welcome()->count())->toBe(0)
        ->and(welcomeNotifications($user))->toBe(0);
    Mail::assertNotQueued(WelcomeDiscountMail::class);
});

it('usa la percentuale e i giorni scelti dall\'admin per i nuovi codici, anche nell\'email', function () {
    Mail::fake();
    WelcomeDiscount::saveSettings(true, 20, 10);

    $user = verifiedCustomer('venti@example.test');
    $code = Discount::welcome()->sole();

    expect((float) $code->value)->toBe(20.0)
        ->and((int) round($code->starts_at->diffInDays($code->ends_at)))->toBe(10);
    Mail::assertQueued(WelcomeDiscountMail::class, function (WelcomeDiscountMail $mail) {
        $mail->build();

        return str_contains($mail->subject, '20%') && $mail->viewData['days'] === 10;
    });
});

it('spento: un codice ancora valido viene rifiutato al pagamento', function () {
    Mail::fake();
    $user = verifiedCustomer('anna@example.test');
    $code = Discount::welcome()->sole();
    Sanctum::actingAs($user);

    $this->postJson('/api/discounts/check', ['code' => $code->code])->assertOk();

    WelcomeDiscount::saveSettings(false, 15, 30);

    $this->postJson('/api/discounts/check', ['code' => $code->code])
        ->assertStatus(422)
        ->assertJsonFragment(['I codici di benvenuto non sono più attivi.']);

    // E non compare più tra quelli che l'admin può scegliere nell'ordine del cliente.
    expect(Discount::usableWelcomeFor($user->id)->count())->toBe(0);
});

it('fa scadere i codici non usati senza toccare gli ordini già fatti con il codice', function () {
    Mail::fake();
    $unused = verifiedCustomer('libera@example.test');
    $buyer = verifiedCustomer('compra@example.test');
    $unusedCode = Discount::welcome()->where('user_id', $unused->id)->sole();
    $usedCode = Discount::welcome()->where('user_id', $buyer->id)->sole();
    $usedEndsAt = $usedCode->ends_at->toDateTimeString();

    // Ordine già fatto con il codice: 100 € di prodotti, 15% di sconto, 5 € di spedizione.
    $order = Order::create([
        'user_id' => $buyer->id, 'customer_name' => 'Compra', 'customer_email' => $buyer->email,
        'status' => 'nuovo', 'discount_id' => $usedCode->id, 'shipping_cost' => 5, 'total' => 0,
    ]);
    $product = \App\Models\Product::create([
        'category_id' => \App\Models\Category::create(['name' => 'Viso'])->id,
        'name' => 'Crema', 'slug' => 'crema', 'price' => 100, 'stock' => 10, 'is_active' => true,
    ]);
    $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]);
    $order->recalculateTotal();
    expect((float) $order->fresh()->total)->toBe(90.0);

    WelcomeDiscount::saveSettings(false, 15, 30);
    expect(WelcomeDiscount::expireUnused())->toBe(1);

    expect($unusedCode->fresh()->ends_at->isPast() || $unusedCode->fresh()->ends_at->isNow())->toBeTrue()
        ->and($unusedCode->fresh()->is_active)->toBeTrue()          // scaduto, non disattivato
        ->and($usedCode->fresh()->ends_at->toDateTimeString())->toBe($usedEndsAt)
        ->and(welcomeNotifications($unused))->toBe(0)              // la notifica col codice sparisce
        ->and(welcomeNotifications($buyer))->toBe(1);

    // Ricalcolando l'ordine già fatto lo sconto resta.
    $order->fresh()->recalculateTotal();
    expect((float) $order->fresh()->total)->toBe(90.0);

    // Riattivando, il codice scaduto non torna valido.
    WelcomeDiscount::saveSettings(true, 15, 30);
    expect($unusedCode->fresh()->errorFor($unused))->toBe('Il tuo codice di benvenuto è scaduto.');
});

it('l\'admin spegne il codice e fa scadere quelli inviati dal pulsante Impostazioni', function () {
    Mail::fake();
    $customer = verifiedCustomer('cliente@example.test');
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get('/admin/codici-di-benvenuto')->assertOk()->assertSee('Attivo: un codice personale');

    Livewire::test(ListWelcomeCodes::class)
        ->callAction('welcomeSettings', data: ['enabled' => false, 'percent' => 15, 'days' => 30, 'expire_unused' => true])
        ->assertHasNoActionErrors();

    expect(WelcomeDiscount::enabled())->toBeFalse()
        ->and(Discount::welcome()->where('user_id', $customer->id)->sole()->errorFor($customer))
        ->toBe('I codici di benvenuto non sono più attivi.');

    $this->get('/admin/codici-di-benvenuto')->assertOk()->assertSee('DISATTIVATO');
});

it('nell\'email all\'admin per un ordine annullato parla del codice solo se si può davvero riusare', function () {
    Mail::fake();
    $buyer = verifiedCustomer('annulla@example.test');
    $code = Discount::welcome()->sole();
    $order = Order::create([
        'user_id' => $buyer->id, 'customer_name' => 'Annulla', 'customer_email' => $buyer->email,
        'status' => 'annullato', 'discount_id' => $code->id, 'shipping_cost' => 0, 'total' => 10,
    ]);

    $html = (new OrderChangedForAdmin($order, [], OrderEvent::TYPE_CANCELLED))->render();
    expect($html)->toContain('torna utilizzabile fino al');

    WelcomeDiscount::saveSettings(false, 15, 30);

    $html = (new OrderChangedForAdmin($order->fresh(), [], OrderEvent::TYPE_CANCELLED))->render();
    expect($html)->not->toContain('codice di benvenuto');
});
