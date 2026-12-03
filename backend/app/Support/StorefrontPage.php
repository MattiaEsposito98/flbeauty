<?php

namespace App\Support;

use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;

/**
 * Pagine prodotto e categoria del negozio già pronte per Google (prerendering lato server).
 *
 * Il negozio è una SPA: per Google `/prodotti/xyz` sarebbe una pagina vuota finché non esegue il
 * JavaScript. Qui prendiamo lo stesso `index.html` del negozio (quello di frontend/dist, nella cartella
 * pubblica del dominio) e ci scriviamo dentro titolo, descrizione, canonical, anteprime social, dati
 * strutturati e il testo della pagina. Quando il browser carica il JavaScript, React sostituisce questo
 * contenuto con la pagina vera. I testi devono restare uguali a quelli di `ProductDetail.jsx` e `Catalog.jsx`.
 *
 * Vedi StorefrontController (rotte, errori e ripiego sulla pagina normale) e docs/SEO.md.
 */
class StorefrontPage
{
    public const SITE_NAME = 'F&L Beauty';

    public const PER_PAGE = 24;   // come PAGE_SIZE in frontend/src/pages/Catalog.jsx

    /** L'`index.html` del negozio (da `shop.storefront_index`, dalla cartella pubblica del dominio o accanto al backend). */
    public static function template(): ?string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';

        foreach (array_filter([
            config('shop.storefront_index'),
            $documentRoot !== '' ? rtrim($documentRoot, '/\\').'/index.html' : null,
            base_path('../index.html'),
        ]) as $path) {
            if (is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return null;
    }

    /**
     * Pagina del prodotto, o null se non esiste o non è attivo.
     *
     * @return array<string, mixed>|null
     */
    public static function product(string $slug): ?array
    {
        $product = Product::query()
            ->with(['category', 'brand', 'activeVariants'])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (! $product) {
            return null;
        }

        // Stessi dati dell'API (/api/products/{slug}), come array semplici.
        $data = json_decode((string) json_encode((new ProductResource($product))->resolve()), true);

        // Nel pannello i nomi possono avere spazi in più (« PALETTE »): nelle pagine per Google no.
        $data['name'] = trim($data['name']);
        foreach (['category', 'brand'] as $relation) {
            if (! empty($data[$relation])) {
                $data[$relation]['name'] = trim($data[$relation]['name']);
            }
        }
        $data['variants'] = array_map(fn ($variant) => [...$variant, 'name' => trim($variant['name'])], $data['variants'] ?? []);

        $path = '/prodotti/'.$data['slug'];
        $url = self::siteUrl().$path;
        $description = ! empty($data['description'])
            ? self::truncate($data['description'], 155)
            : "{$data['name']} su ".self::SITE_NAME.': prodotti beauty scelti con cura. Ordina online e ricevi a casa tua.';
        $images = $data['images'] ?? [];
        $variants = $data['variants'] ?? [];

        $seller = ['@type' => 'Organization', 'name' => self::SITE_NAME];
        $offer = fn (?string $name, $price, bool $available) => [
            '@type' => 'Offer',
            ...($name ? ['name' => $name] : []),
            'url' => $url,
            'priceCurrency' => 'EUR',
            'price' => number_format((float) $price, 2, '.', ''),
            'itemCondition' => 'https://schema.org/NewCondition',
            'availability' => $available ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'seller' => $seller,
        ];

        if (! empty($data['has_variants']) && $variants !== []) {
            $prices = array_column($variants, 'price');
            $offers = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => 'EUR',
                'lowPrice' => number_format((float) min($prices), 2, '.', ''),
                'highPrice' => number_format((float) max($prices), 2, '.', ''),
                'offerCount' => count($variants),
                'availability' => $data['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'offers' => array_map(fn ($v) => $offer($v['name'], $v['price'], (bool) $v['in_stock']), $variants),
            ];
        } else {
            $offers = $offer(null, $data['price'], (bool) $data['in_stock']);
        }

        $category = $data['category'] ?? null;

        $jsonLd = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $data['name'],
                'description' => $description,
                'url' => $url,
                ...($images !== [] ? ['image' => $images] : []),
                ...($category ? ['category' => $category['name']] : []),
                'brand' => ['@type' => 'Brand', 'name' => $data['brand']['name'] ?? self::SITE_NAME],
                'offers' => $offers,
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Catalogo', 'item' => self::siteUrl()],
                    ...($category ? [['@type' => 'ListItem', 'position' => 2, 'name' => $category['name'], 'item' => self::siteUrl().'/categoria/'.$category['slug']]] : []),
                    ['@type' => 'ListItem', 'position' => $category ? 3 : 2, 'name' => $data['name'], 'item' => $url],
                ],
            ],
        ];

        $body = '<main class="prerender">'
            .'<nav aria-label="Percorso"><a href="/">Catalogo</a>'
            .($category ? ' &rsaquo; <a href="/categoria/'.self::e($category['slug']).'">'.self::e($category['name']).'</a>' : '')
            .'</nav>'
            .'<h1>'.self::e($data['name']).'</h1>'
            .(($data['brand']['name'] ?? null) ? '<p>'.self::e($data['brand']['name']).'</p>' : '')
            .($images !== [] ? '<img src="'.self::e($images[0]).'" alt="'.self::e($data['name']).'" width="320" />' : '')
            .'<p><strong>'.self::price($data['price']).'</strong> &middot; '.($data['in_stock'] ? 'Disponibile' : 'Esaurito').'</p>'
            .($variants !== [] ? '<p>'.self::e($data['variant_label'] ?? 'Varianti').': '.self::e(implode(', ', array_column($variants, 'name'))).'</p>' : '')
            .(! empty($data['description']) ? '<div>'.nl2br(self::e($data['description'])).'</div>' : '')
            .'</main>';

        return [
            'title' => $data['name'].' | '.self::SITE_NAME,
            'description' => $description,
            'canonical' => $url,
            'image' => $images[0] ?? null,
            'type' => 'product',
            'robots' => 'index, follow',
            'jsonLd' => $jsonLd,
            'body' => $body,
        ];
    }

    /**
     * Pagina di una categoria (con l'elenco dei prodotti linkati): array se esiste, null se non esiste
     * o non è attiva, false se è meglio servire la pagina normale (nessun prodotto, pagina oltre l'ultima).
     *
     * @return array<string, mixed>|false|null
     */
    public static function category(string $slug, int $page): array|false|null
    {
        $category = Category::query()->where('slug', $slug)->where('is_active', true)->first();

        if (! $category) {
            return null;
        }

        $products = Product::query()
            ->with('brand')
            ->where('is_active', true)
            ->where('category_id', $category->id)
            ->orderBy('name')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        if ($products->isEmpty()) {
            return false;
        }

        $name = trim($category->name);
        $path = '/categoria/'.$category->slug;
        $canonical = self::siteUrl().$path.($page > 1 ? "?page={$page}" : '');
        $description = $category->description
            ?: "Scopri la categoria {$name} di ".self::SITE_NAME.': prodotti beauty scelti con cura, con spedizione in tutta Italia.';

        $items = $products->map(fn (Product $p) => '<li><a href="/prodotti/'.self::e($p->slug).'">'.self::e(trim($p->name)).'</a>'
            .($p->brand ? ' &middot; '.self::e(trim($p->brand->name)) : '').' &mdash; '.self::price($p->price).'</li>')->implode('');

        $pagination = '';
        if ($page > 1) {
            $pagination .= '<a href="'.$path.($page > 2 ? '?page='.($page - 1) : '').'">Pagina precedente</a> ';
        }
        if ($products->hasMorePages()) {
            $pagination .= '<a href="'.$path.'?page='.($page + 1).'">Pagina successiva</a>';
        }

        $body = '<main class="prerender">'
            .'<nav aria-label="Percorso"><a href="/">Catalogo</a></nav>'
            .'<h1>'.self::e($name).'</h1>'
            .($category->description ? '<p>'.self::e($category->description).'</p>' : '')
            .'<ul>'.$items.'</ul>'
            .($pagination !== '' ? '<nav aria-label="Pagine">'.$pagination.'</nav>' : '')
            .'</main>';

        return [
            'title' => $name.($page > 1 ? " – pagina {$page}" : '').' | '.self::SITE_NAME,
            'description' => $description,
            'canonical' => $canonical,
            'image' => null,
            'type' => 'website',
            'robots' => 'index, follow',
            'jsonLd' => [],
            'body' => $body,
        ];
    }

    /** Pagina «non trovata»: stessa pagina del negozio, `noindex`, senza contenuto (ci pensa React a mostrare il messaggio). */
    public static function notFound(string $title): array
    {
        return [
            'title' => $title.' | '.self::SITE_NAME,
            'description' => null,
            'canonical' => null,
            'image' => null,
            'type' => null,
            'robots' => 'noindex, follow',
            'jsonLd' => [],
            'body' => '',
        ];
    }

    /**
     * Scrive la pagina dentro l'`index.html` del negozio. I tag che non trova nel modello restano
     * come sono (valori di default), così un cambio dell'index.html non rompe la pagina.
     *
     * @param  array<string, mixed>  $page
     */
    public static function render(string $template, array $page): string
    {
        $html = self::replaceOnce('#<title>.*?</title>#s', '<title>'.self::e($page['title']).'</title>', $template);

        $metas = [
            ['name', 'robots', $page['robots']],
            ['name', 'description', $page['description']],
            ['property', 'og:type', $page['type']],
            ['property', 'og:title', $page['title']],
            ['property', 'og:description', $page['description']],
            ['property', 'og:url', $page['canonical']],
            ['property', 'og:image', $page['image']],
            ['name', 'twitter:title', $page['title']],
            ['name', 'twitter:description', $page['description']],
            ['name', 'twitter:image', $page['image']],
        ];

        foreach ($metas as [$attribute, $key, $value]) {
            if ($value === null) {
                continue;   // resta il valore di default della pagina iniziale
            }

            $html = self::replaceOnce(
                '#<meta\s+'.$attribute.'="'.preg_quote($key, '#').'"\s+content="[^"]*"\s*/?>#s',
                '<meta '.$attribute.'="'.$key.'" content="'.self::e($value).'" />',
                $html
            );
        }

        if ($page['canonical'] !== null) {
            $html = self::replaceOnce(
                '#<link\s+rel="canonical"\s+href="[^"]*"\s*/?>#s',
                '<link rel="canonical" href="'.self::e($page['canonical']).'" />',
                $html
            );
        }

        $scripts = '';
        foreach ($page['jsonLd'] as $block) {
            $scripts .= '<script type="application/ld+json" data-seo="prerender">'
                .json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
                .'</script>';
        }

        if ($scripts !== '') {
            $html = self::replaceOnce('#</head>#', $scripts.'</head>', $html);
        }

        if ($page['body'] !== '') {
            $html = self::replaceOnce('#<div id="root">\s*</div>#', '<div id="root">'.$page['body'].'</div>', $html);
        }

        return $html;
    }

    /** Sostituzione letterale (il testo nuovo non è un'espressione: `$` e `\` restano com'è). */
    private static function replaceOnce(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace_callback($pattern, fn () => $replacement, $subject, 1) ?? $subject;
    }

    private static function siteUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/');
    }

    private static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function price(float|int|string $value): string
    {
        return number_format((float) $value, 2, ',', '.').' €';
    }

    /** Come `truncate()` di ProductDetail.jsx: spazi compattati e taglio senza spezzare l'ultima parola. */
    private static function truncate(string $text, int $max): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (mb_strlen($clean) <= $max) {
            return $clean;
        }

        return preg_replace('/\s+\S*$/u', '', mb_substr($clean, 0, $max - 1)).'…';
    }
}
