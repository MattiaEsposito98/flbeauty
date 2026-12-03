<?php

namespace App\Http\Controllers;

use App\Support\StorefrontPage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Pagine prodotto e categoria per Google: l'`index.html` del negozio con già dentro titolo, dati
 * strutturati e testo (vedi StorefrontPage). Il `.htaccess` del negozio manda qui /prodotti/{slug} e
 * /categoria/{slug}. Rotte senza sessione né cookie (routes: bootstrap/app.php).
 *
 * Regola di sicurezza: se qualcosa va storto si serve la pagina normale del negozio, come prima.
 */
class StorefrontController extends Controller
{
    public function product(string $slug): Response
    {
        return $this->respond(fn () => StorefrontPage::product($slug), 'Prodotto non disponibile');
    }

    public function category(Request $request, string $slug): Response
    {
        // Ricerche, filtro per marca e altri parametri: pagine non indicizzabili, le gestisce il negozio come prima.
        if ($request->query->count() > 0 && array_keys($request->query->all()) !== ['page']) {
            return $this->plain();
        }

        $page = max(1, (int) $request->query('page', 1));

        return $this->respond(fn () => StorefrontPage::category($slug, $page), 'Categoria non trovata');
    }

    /**
     * @param  callable(): (array<string, mixed>|false|null)  $build  array = pagina, null = non esiste, false = pagina normale
     */
    private function respond(callable $build, string $notFoundTitle): Response
    {
        $template = StorefrontPage::template();

        if ($template === null) {
            abort(404);
        }

        try {
            $page = $build();

            if ($page === false) {
                return $this->html($template, 200);
            }

            if ($page === null) {
                return $this->html(StorefrontPage::render($template, StorefrontPage::notFound($notFoundTitle)), 404);
            }

            return $this->html(StorefrontPage::render($template, $page), 200);
        } catch (Throwable $e) {
            report($e);

            return $this->html($template, 200);
        }
    }

    private function plain(): Response
    {
        $template = StorefrontPage::template();

        return $template === null ? abort(404) : $this->html($template, 200);
    }

    private function html(string $content, int $status): Response
    {
        return response($content, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // Sempre riletta: dopo un deploy i file del negozio cambiano nome.
            'Cache-Control' => 'no-cache',
        ]);
    }
}
