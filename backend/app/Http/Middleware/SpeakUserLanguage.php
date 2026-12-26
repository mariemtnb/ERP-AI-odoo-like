<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Answers in the language of the screen (Accept-Language). The code writes its
 * messages in English; the French ones are looked up here, on the way out, so
 * that no message can be forgotten in one place and translated in another.
 *
 * Two dictionaries: lang/fr/answers.php (what the server replies) and
 * lang/fr/records.php (texts the software wrote itself on entries, movements
 * and alerts). A text found in neither is left as it is.
 */
class SpeakUserLanguage
{
    /** Where a text written by the software can be read. Names typed by people are not touched. */
    private const RECORD_KEYS = ['description', 'memo', 'reason', 'account_name', 'title', 'body', 'label'];

    /** States quoted inside a message. */
    private const STATES = [
        'draft' => 'brouillon', 'confirmed' => 'confirmé', 'partial' => 'partiel', 'received' => 'reçu', 'cancelled' => 'annulé',
        'pending' => 'en attente', 'pending_approval' => "en attente d'approbation", 'approved' => 'approuvé', 'rejected' => 'refusé',
        'paid' => 'payé', 'done' => 'terminé', 'completed' => 'terminé', 'in_progress' => 'en cours', 'open' => 'ouvert', 'closed' => 'fermé',
        'shipped' => 'expédié', 'delivered' => 'livré', 'active' => 'actif', 'validated' => 'validé', 'deposited' => 'remis en banque',
        'cleared' => 'encaissé', 'bounced' => 'impayé', 'filed' => 'déposée', 'locked' => 'verrouillée', 'cheque' => 'chèque',
        'asset' => "d'actif", 'expense' => 'de charges', 'revenue' => 'de produits', 'Cheque' => 'Chèque',
    ];

    /** @var array<string,array{exact: array<string,string>, patterns: list<array{0: string, 1: string}>}> */
    private static array $books = [];

    public function handle(Request $request, Closure $next)
    {
        $french = $request->getPreferredLanguage(['en', 'fr']) === 'fr';
        if ($french) {
            app()->setLocale('fr');
        }

        $response = $next($request);
        $response->headers->set('Vary', 'Accept-Language', false);
        if (! $french || ! $response instanceof JsonResponse) {
            return $response;
        }

        $data = $response->getData();
        $changed = false;
        if ($response->getStatusCode() >= 400) {
            $this->answers($data, $changed);
        } else {
            if (is_object($data) && is_string($data->detail ?? null)) {
                $this->swap($data->detail, 'answers', $changed);
            }
            $this->records($data, $changed);
        }

        return $changed ? $response->setData($data) : $response;
    }

    /** Every text of a refusal is a message. */
    private function answers(mixed &$node, bool &$changed): void
    {
        if (is_string($node)) {
            $this->swap($node, 'answers', $changed);
        } elseif (is_array($node) || is_object($node)) {
            foreach ($node as &$child) {
                $this->answers($child, $changed);
            }
        }
    }

    private function records(mixed &$node, bool &$changed): void
    {
        if (! is_array($node) && ! is_object($node)) {
            return;
        }
        // The accounts created with the software: a four-digit code and one of the default names.
        if (is_object($node)) {
            $code = $node->code ?? $node->account ?? $node->account_code ?? null;
            if (is_string($node->name ?? null) && is_scalar($code) && preg_match('/^\d{4}$/', (string) $code)) {
                $this->swap($node->name, 'records', $changed, exactOnly: true);
            }
        }
        foreach ($node as $key => &$child) {
            if (is_string($child)) {
                if (in_array($key, self::RECORD_KEYS, true)) {
                    $this->swap($child, 'records', $changed);
                } elseif ($key === 'message') {
                    $this->swap($child, 'answers', $changed);
                }
            } else {
                $this->records($child, $changed);
            }
        }
    }

    private function swap(string &$text, string $book, bool &$changed, bool $exactOnly = false): void
    {
        $to = self::translate($text, $book, $exactOnly);
        if ($to !== null && $to !== $text) {
            $text = $to;
            $changed = true;
        }
    }

    public static function translate(string $text, string $book = 'answers', bool $exactOnly = false): ?string
    {
        self::$books[$book] ??= self::open($book);
        if ($text === '' || isset(self::$books[$book]['exact'][$text])) {
            return self::$books[$book]['exact'][$text] ?? null;
        }
        if ($exactOnly || strlen($text) > 1000) {
            return null;
        }
        // "Credit control: reason. reason." — several messages in one.
        if ($book === 'answers' && str_starts_with($text, 'Credit control: ')) {
            $parts = preg_split('/(?<=\.) (?=[A-Z0-9])/', substr($text, 16));

            return 'Contrôle du crédit : '.implode(' ', array_map(fn ($p) => self::translate($p) ?? $p, $parts));
        }
        foreach (self::$books[$book]['patterns'] as [$regex, $french]) {
            if (preg_match($regex, $text, $m)) {
                return preg_replace_callback('/\{(\w)\}/', fn ($h) => self::STATES[$m[$h[1]] ?? ''] ?? $m[$h[1]] ?? '', $french);
            }
        }

        return null;
    }

    /** Longest texts first, so that a precise pattern wins over a loose one. */
    private static function open(string $book): array
    {
        $exact = $patterns = [];
        foreach (require lang_path("fr/{$book}.php") as $english => $french) {
            if (! str_contains($english, '{')) {
                $exact[$english] = $french;

                continue;
            }
            $regex = preg_replace_callback('/\\\\\{(\w)\\\\\}/', fn ($h) => in_array($h[1], ['n', 'm'], true)
                ? "(?<{$h[1]}>[A-Z]{2,}[-\\w\\/]*\\d[-\\w\\/]*)" : "(?<{$h[1]}>.+?)", preg_quote($english, '/'));
            $patterns[] = ['/^'.$regex.'$/su', $french, strlen(preg_replace('/\{\w\}/', '', $english))];
        }
        usort($patterns, fn ($a, $b) => $b[2] <=> $a[2]);

        return ['exact' => $exact, 'patterns' => $patterns];
    }
}
