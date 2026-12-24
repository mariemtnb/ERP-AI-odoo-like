<?php

namespace App\Services\Liasse;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * One form of the liasse fiscale, read from the DGI schema (resources/liasse,
 * unmodified): its lines in order, their labels and sign rules, and the
 * totals the schema asserts ("X = sum(A, B, (-1)*C …)").
 *
 * The schemas are XSD 1.1 (the asserts), which PHP's libxml cannot read. The
 * totals are therefore computed here from those same asserts — so a built
 * file satisfies them by construction — and the structure is validated
 * against a copy with the 1.1 parts removed.
 */
class LiasseSchema
{
    public const NS = 'http://www.impots.finances.gov.tn/liasse';

    private const XS = 'http://www.w3.org/2001/XMLSchema';

    /** @var array<string,self> */
    private static array $cache = [];

    /** @var array<string,array{label: string, positive: bool}> line code => meta, in schema order */
    public array $lines = [];

    /** @var array<int,array{target: string, terms: array<int,array{0: string, 1: int}>}> */
    public array $sums = [];

    private function __construct(public readonly string $form, public readonly string $file) {}

    public static function load(string $form, ?string $file = null): self
    {
        $file ??= $form;
        if (isset(self::$cache[$file])) {
            return self::$cache[$file];
        }
        $s = new self($form, $file);
        $doc = new DOMDocument;
        if (! $doc->load(self::path($file), LIBXML_NONET)) {
            throw new RuntimeException("Liasse schema {$file} unreadable.");
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('xsd', self::XS);

        foreach ($xp->query("//xsd:element[@name='Details']//xsd:element[starts-with(@name, '{$form}')]") as $el) {
            $code = $el->getAttribute('name');
            $text = trim((string) $xp->evaluate('string(xsd:annotation/xsd:documentation)', $el));
            $base = (string) $xp->evaluate('string(.//xsd:extension/@base)', $el) ?: $el->getAttribute('type');
            $label = (string) $xp->evaluate("string(.//xsd:attribute[@name='Libelle']/@default)", $el) ?: preg_replace('/\s*[."].*$/u', '', $text);
            $s->lines[$code] = ['label' => trim($label), 'positive' => str_contains($base, 'Positif')];
        }
        foreach ($xp->query('//xsd:assert/@test') as $t) {
            if (preg_match('/^\s*lf:(F\d+)\s*=\s*sum\s*\((.*)\)\s*$/s', $t->value, $m)) {
                $terms = [];
                preg_match_all('/(\(\s*-1\s*\)\s*\*\s*)?\(?\s*lf:(F\d+)/', $m[2], $tm, PREG_SET_ORDER);
                foreach ($tm as $x) {
                    $terms[] = [$x[2], ($x[1] ?? '') !== '' ? -1 : 1];
                }
                $s->sums[] = ['target' => $m[1], 'terms' => $terms];
            }
        }

        return self::$cache[$file] = $s;
    }

    public static function path(string $file): string
    {
        return resource_path("liasse/{$file}.xsd");
    }

    /**
     * Fill every total from the leaves, following the schema's asserts in
     * dependency order. A total asserted twice (the bilan's net column is
     * both the sum of its lines and gross − depreciation) must agree.
     *
     * @param  array<string,int>  $leaves
     * @return array<string,int> every line of the form
     */
    public function complete(array $leaves): array
    {
        $targets = array_unique(array_column($this->sums, 'target'));
        $v = $leaves;
        foreach ($this->lines as $code => $_) {
            if (! in_array($code, $targets, true)) {
                $v[$code] ??= 0;
            }
        }
        for ($pass = 0, $pending = $this->sums; $pending && $pass < 50; $pass++) {
            $next = [];
            foreach ($pending as $sum) {
                $ready = true;
                $total = 0;
                foreach ($sum['terms'] as [$code, $sign]) {
                    if (! array_key_exists($code, $v)) {
                        $ready = false;
                        break;
                    }
                    $total += $sign * $v[$code];
                }
                if (! $ready) {
                    $next[] = $sum;
                } elseif (! array_key_exists($sum['target'], $v)) {
                    $v[$sum['target']] = $total;
                } elseif ($v[$sum['target']] !== $total) {
                    throw new RuntimeException("{$this->form}: {$sum['target']} is {$v[$sum['target']]} but its lines add up to {$total}.");
                }
            }
            $pending = $next;
        }
        $out = [];
        foreach ($this->lines as $code => $_) {
            $out[$code] = (int) ($v[$code] ?? 0);
        }

        return $out;
    }

    /** Path of a copy of the schemas without the XSD 1.1 parts, for libxml. */
    public static function validationPath(string $file): string
    {
        $src = resource_path('liasse');
        $files = glob("{$src}/*.xsd");
        $hash = substr(sha1(implode('', array_map('sha1_file', $files))), 0, 12);
        $dir = sys_get_temp_dir()."/liasse-xsd-{$hash}";
        if (! is_file("{$dir}/{$file}.xsd")) {
            @mkdir($dir, 0775, true);
            foreach ($files as $f) {
                $doc = new DOMDocument;
                $doc->load($f, LIBXML_NONET);
                $xp = new DOMXPath($doc);
                $xp->registerNamespace('xsd', self::XS);
                foreach (iterator_to_array($xp->query('//xsd:assert | //xsd:assertion | //xsd:alternative')) as $n) {
                    $n->parentNode->removeChild($n);
                }
                $doc->save("{$dir}/".basename($f));
            }
        }

        return "{$dir}/{$file}.xsd";
    }

    /** @return string[] schema errors of a built file */
    public static function validate(string $xml, string $file): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $errors = [];
        $doc = new DOMDocument;
        if (! $doc->loadXML($xml, LIBXML_NONET)) {
            $errors[] = 'XML illisible.';
        } elseif (! $doc->schemaValidate(self::validationPath($file))) {
            foreach (libxml_get_errors() as $e) {
                $errors[] = trim($e->message);
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_unique($errors));
    }
}
