<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // L'index.html vero del negozio (quello da cui parte frontend/dist).
    config([
        'shop.storefront_index' => base_path('../frontend/index.html'),
        'app.frontend_url' => 'https://www.flbeauty.it',
    ]);

    $this->category = Category::create(['name' => 'Trucco', 'slug' => 'trucco', 'is_active' => true]);
});

function makeProduct(array $overrides = []): Product
{
    static $n = 0;
    $n++;

    return Product::create([
        'category_id' => test()->category->id,
        'name' => "Prodotto {$n}",
        'slug' => "prodotto-{$n}",
        'price' => 12.5,
        'stock' => 5,
        'is_active' => true,
        ...$overrides,
    ]);
}

it('serve la pagina prodotto già completa per Google', function () {
    $product = makeProduct(['name' => 'Rossetto Rosa', 'slug' => 'rossetto-rosa', 'description' => 'Un rossetto morbido e luminoso.']);

    $response = $this->get('/prodotti/rossetto-rosa')->assertOk();
    $html = $response->getContent();

    expect($html)
        ->toContain('<title>Rossetto Rosa | F&amp;L Beauty</title>')
        ->toContain('content="Un rossetto morbido e luminoso."')
        ->toContain('<link rel="canonical" href="https://www.flbeauty.it/prodotti/rossetto-rosa" />')
        ->toContain('<meta property="og:type" content="product" />')
        ->toContain('<meta name="robots" content="index, follow" />')
        ->toContain('<h1>Rossetto Rosa</h1>')
        ->toContain('12,50 €')
        ->toContain('Disponibile')
        ->toContain('"@type":"Product"')
        ->toContain('"price":"12.50"')
        ->toContain('"@type":"BreadcrumbList"')
        ->toContain('<div id="root"><main class="prerender">')
        ->toContain('/src/main.jsx');   // la pagina normale del negozio (script e resto) resta intatta

    // Una sola descrizione e un solo canonical: i tag di default sono stati sostituiti, non duplicati.
    expect(substr_count($html, 'name="description"'))->toBe(1)
        ->and(substr_count($html, 'rel="canonical"'))->toBe(1);

    // Niente sessione né cookie su una pagina pubblica.
    expect($response->headers->getCookies())->toBeEmpty();
});

it('toglie gli spazi in più dai nomi (titolo, titolo della pagina, categoria)', function () {
    $this->category->update(['name' => 'Trucco ']);
    makeProduct(['slug' => 'spazi', 'name' => ' PALETTE ORSETTO ']);

    $product = $this->get('/prodotti/spazi')->assertOk()->getContent();
    $category = $this->get('/categoria/trucco')->assertOk()->getContent();

    expect($product)->toContain('<title>PALETTE ORSETTO | F&amp;L Beauty</title>')->toContain('<h1>PALETTE ORSETTO</h1>')
        ->and($category)->toContain('<title>Trucco | F&amp;L Beauty</title>')->toContain('<h1>Trucco</h1>')
        ->toContain('<a href="/prodotti/spazi">PALETTE ORSETTO</a>');
});

it('usa un intervallo di prezzo quando il prodotto ha varianti', function () {
    $product = makeProduct(['slug' => 'ombretto', 'name' => 'Ombretto', 'variant_label' => 'Colore']);
    ProductVariant::create(['product_id' => $product->id, 'name' => 'Rosa', 'price' => 8, 'stock' => 3, 'is_active' => true]);
    ProductVariant::create(['product_id' => $product->id, 'name' => 'Blu', 'price' => 10, 'stock' => 0, 'is_active' => true]);
    $product->syncStockFromVariants();

    $html = $this->get('/prodotti/ombretto')->assertOk()->getContent();

    expect($html)
        ->toContain('"@type":"AggregateOffer"')
        ->toContain('"lowPrice":"8.00"')
        ->toContain('"highPrice":"10.00"')
        ->toContain('Colore: Rosa, Blu');
});

it('protegge i testi: niente HTML dai nomi e dalle descrizioni', function () {
    makeProduct(['slug' => 'strano', 'name' => 'Crema <script>alert(1)</script>', 'description' => '"><img src=x onerror=alert(1)>']);

    $html = $this->get('/prodotti/strano')->assertOk()->getContent();

    expect($html)
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<img src=x onerror=alert(1)>')
        ->toContain('Crema &lt;script&gt;alert(1)&lt;/script&gt;');
});

it('risponde 404 con noindex a un prodotto che non esiste o non è attivo', function () {
    makeProduct(['slug' => 'nascosto', 'is_active' => false]);

    foreach (['/prodotti/nascosto', '/prodotti/non-esiste'] as $url) {
        $html = $this->get($url)->assertNotFound()->getContent();

        expect($html)
            ->toContain('<meta name="robots" content="noindex, follow" />')
            ->toContain('<div id="root"></div>')      // il resto lo mostra il negozio
            ->not->toContain('class="prerender"');
    }
});

it('serve la categoria con i prodotti linkati e la paginazione', function () {
    foreach (range(1, 30) as $i) {
        makeProduct(['name' => sprintf('Articolo %02d', $i), 'slug' => sprintf('articolo-%02d', $i)]);
    }

    $first = $this->get('/categoria/trucco')->assertOk()->getContent();

    expect($first)
        ->toContain('<title>Trucco | F&amp;L Beauty</title>')
        ->toContain('<link rel="canonical" href="https://www.flbeauty.it/categoria/trucco" />')
        ->toContain('<a href="/prodotti/articolo-01">Articolo 01</a>')
        ->toContain('<a href="/prodotti/articolo-24">Articolo 24</a>')
        ->not->toContain('articolo-25')
        ->toContain('<a href="/categoria/trucco?page=2">Pagina successiva</a>');

    $second = $this->get('/categoria/trucco?page=2')->assertOk()->getContent();

    expect($second)
        ->toContain('<title>Trucco – pagina 2 | F&amp;L Beauty</title>')
        ->toContain('<link rel="canonical" href="https://www.flbeauty.it/categoria/trucco?page=2" />')
        ->toContain('<a href="/prodotti/articolo-25">Articolo 25</a>')
        ->toContain('<a href="/categoria/trucco">Pagina precedente</a>')
        ->not->toContain('Pagina successiva');
});

it('lascia alla pagina normale del negozio ricerche, filtri, categorie vuote e pagine oltre l\'ultima', function () {
    makeProduct();
    Category::create(['name' => 'Vuota', 'slug' => 'vuota', 'is_active' => true]);

    foreach (['/categoria/trucco?marca=yara', '/categoria/trucco?q=rossetto', '/categoria/vuota', '/categoria/trucco?page=9'] as $url) {
        $html = $this->get($url)->assertOk()->getContent();

        expect($html)
            ->toContain('<title>F&amp;L Beauty | Prodotti beauty scelti con cura</title>')
            ->not->toContain('class="prerender"');
    }

    $this->get('/categoria/non-esiste')->assertNotFound();
});

it('ripiega sulla pagina normale se la preparazione della pagina fallisce', function () {
    makeProduct(['slug' => 'ok']);
    // Un guasto a metà (qui: una tabella che manca) non deve mai lasciare la pagina senza negozio.
    \Illuminate\Support\Facades\Schema::drop('product_variants');

    $html = $this->get('/prodotti/ok')->assertOk()->getContent();

    expect($html)
        ->toContain('<title>F&amp;L Beauty | Prodotti beauty scelti con cura</title>')
        ->toContain('<div id="root"></div>');
});

it('risponde 404 se non trova l\'index.html del negozio', function () {
    config(['shop.storefront_index' => base_path('non-esiste.html')]);
    makeProduct(['slug' => 'ok']);

    // Nei test non esiste nemmeno la cartella pubblica del dominio: stessa risposta di una pagina inesistente.
    $this->get('/prodotti/ok')->assertNotFound();
});
