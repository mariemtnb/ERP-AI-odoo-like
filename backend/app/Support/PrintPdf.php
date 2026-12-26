<?php

namespace App\Support;

use Illuminate\Http\Response;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/** A printed document made from a view, in French, Arabic (right to left) or both. */
class PrintPdf
{
    private string $html;

    private string $lang;

    private array|string $paper = 'A4';

    private bool $numbered = false;

    private function __construct(string $view, array $data)
    {
        $this->lang = PrintLang::current();
        $this->html = view($view, $data)->render();
    }

    public static function loadView(string $view, array $data = []): self
    {
        return new self($view, $data);
    }

    /** A paper name, or [x0, y0, x1, y1] in points. */
    public function setPaper(array|string $paper): self
    {
        $this->paper = is_array($paper)
            ? [($paper[2] - $paper[0]) * 25.4 / 72, ($paper[3] - $paper[1]) * 25.4 / 72]
            : ucfirst($paper);

        return $this;
    }

    /** "Page n / N" at the bottom of every page. */
    public function numbered(): self
    {
        $this->numbered = true;

        return $this;
    }

    /** An mPDF document set up for this app (Arabic letters are joined by the library). */
    public static function document(array $config = []): Mpdf
    {
        $dir = storage_path('framework/cache/mpdf');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return new Mpdf($config + [
            'tempDir' => $dir, 'mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavusans',
            'autoScriptToLang' => false, 'autoLangToFont' => false,
            'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 11, 'margin_bottom' => 13,
            'margin_header' => 4, 'margin_footer' => 5,
        ]);
    }

    public function output(): string
    {
        // A long ledger needs more memory than an ordinary page.
        if (($now = ini_parse_quantity((string) ini_get('memory_limit'))) > 0 && $now < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
        $pdf = self::document(['format' => $this->paper]);
        $html = self::alignHeads($this->html);
        if ($this->lang !== 'fr') {
            $html = self::keepNumbersWhole($html);
        }
        if ($this->lang === 'ar') {
            $pdf->SetDirectionality('rtl');
            $html = self::mirror($html);
        }
        if ($this->numbered) {
            $pdf->SetHTMLFooter('<div style="text-align:right;font-size:7pt;color:#6b7280">'
                .PrintLang::using($this->lang, fn () => PrintLang::html('Page {a} / {b}', '{PAGENO}', '{nbpg}')).'</div>');
        }
        $pdf->WriteHTML($html);

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    public function download(string $name): Response
    {
        return $this->respond($name, 'attachment');
    }

    public function stream(string $name): Response
    {
        return $this->respond($name, 'inline');
    }

    private function respond(string $name, string $how): Response
    {
        return new Response($this->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $how.'; filename="'.str_replace(['"', '/', '\\'], '-', $name).'"',
        ]);
    }

    /**
     * Numbers and codes read left to right even inside Arabic: without help
     * "1 234,000" prints as "234,000 1", "+216 71…" and "123456-78" backwards.
     */
    private static function keepNumbersWhole(string $html): string
    {
        return self::onText($html, fn (string $t) => preg_replace([
            '/(?<=\d) (?=\d)/u',
            '/(?<![\p{L}\p{N}])(?=[+-]\d|\d+[-\/][\dA-Z])/u',
            '/(?<![\p{L}\p{N}] )(?<![\p{L}\p{N}])(?=\d+ [A-Za-z])/u',
            '/([A-Za-z0-9] \([^()\p{Arabic}]*\))/u',
        ], ["\u{00A0}", "\u{200E}", "\u{200E}", "$1\u{200E}"], $t));
    }

    /** Heads of amount columns are marked class="r": the library ignores it when "th" has its own rule. */
    private static function alignHeads(string $html): string
    {
        return preg_replace_callback('/<th class="r"( style="([^"]*)")?/', fn ($m) => '<th class="r" style="text-align:right;'.($m[2] ?? '').'"', $html);
    }

    /** Swap left and right in the styles, for a page read from the right. */
    private static function mirror(string $html): string
    {
        $swap = fn (string $css) => preg_replace_callback('/\b(left|right)\b/', fn ($m) => $m[1] === 'left' ? 'right' : 'left', $css);
        $html = preg_replace_callback('/<style\b.*?<\/style>/s', fn ($m) => $swap($m[0]), $html);

        return preg_replace_callback('/(?<=style="|align=")[^"]*(?=")/', fn ($m) => $swap($m[0]), $html);
    }

    /** Apply $fn to the text between the tags, leaving tags and styles alone. */
    private static function onText(string $html, callable $fn): string
    {
        $parts = preg_split('/(<style\b.*?<\/style>|<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $p) {
            if ($i % 2 === 0) {
                $parts[$i] = $fn($p);
            }
        }

        return implode('', $parts);
    }
}
