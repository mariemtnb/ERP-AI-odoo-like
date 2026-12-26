<?php

namespace App\Services\OfficialForms;

use App\Support\PrintPdf;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * An official form of the Tunisian tax administration (DGI), in Arabic, filled
 * in: the ministry's own PDF is the background and the values are written on it.
 *
 * resources/forms/dgi/{form}.pdf   the form as published
 * resources/forms/dgi/{form}.json  where each value goes: name => [page, kind,
 *                                  rectangle(s) in points from the top left]
 *   line   on a dotted line      cell   in the middle of a table cell
 *   boxes  one character per box
 */
class OfficialForm
{
    /** The forms offered blank, with their French and Arabic names. */
    public const FORMS = [
        'declaration-mensuelle-2026' => ['Déclaration mensuelle des impôts (2026)', 'التصريح الشهري بالأداءات (2026)'],
        'acompte-provisionnel' => ['Déclaration d’acompte provisionnel', 'التصريح بالقسط الاحتياطي'],
        'acompte-pieces-jointes' => ['Annexe de l’acompte provisionnel (retenues subies)', 'ملحق القسط الاحتياطي (قائمة المبالغ المخصومة من المورد)'],
        'impot-societes-2026' => ['Déclaration annuelle de l’impôt sur les sociétés (2026)', 'التصريح السنوي بالضريبة على الشركات (2026)'],
        'declaration-employeur-2025' => ['Déclaration de l’employeur (2025)', 'تصريح المؤجر (2025)'],
        'certificat-retenue' => ['Certificat de retenue à la source', 'شهادة خصم من المورد'],
        'certificat-salaires' => ['Certificat de retenue sur salaires', 'شهادة خصم من المورد بعنوان المرتبات والأجور'],
        'certificat-honoraires' => ['Certificat de retenue — honoraires', 'شهادة خصم من المورد بعنوان الأتعاب'],
        'certificat-marches-publics' => ['Certificat de retenue — montants ≥ 1 000 D et marchés', 'شهادة خصم من المورد بعنوان الصفقات والمبالغ'],
    ];

    private const MM = 25.4 / 72;

    /** Height of the text above the bottom of its dotted line, as a share of the line. */
    private const DOTS = 0.38;

    private const FONT = 'dejavusanscondensed';

    public static function path(string $form): string
    {
        return resource_path("forms/dgi/{$form}.pdf");
    }

    /**
     * @param  array<string,mixed>|list<array{int, array<string,mixed>}>  $values  name => value for every
     *         page, or a list of [page, values] to choose, repeat and order the pages
     */
    public static function fill(string $form, array $values): string
    {
        $fields = json_decode(file_get_contents(resource_path("forms/dgi/{$form}.json")), true);
        $pdf = PrintPdf::document(['margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0,
            'margin_header' => 0, 'margin_footer' => 0, 'default_font' => self::FONT]);
        $pdf->SetAutoPageBreak(false);
        $count = $pdf->setSourceFile(self::path($form));
        $sheets = array_is_list($values) ? $values : array_map(fn ($p) => [$p, $values], range(1, $count));

        foreach ($sheets as [$page, $data]) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPageByArray(['orientation' => $size['width'] > $size['height'] ? 'L' : 'P',
                'sheet-size' => [min($size['width'], $size['height']), max($size['width'], $size['height'])]]);
            $pdf->useTemplate($template);
            foreach ($data as $name => $value) {
                if ($value === null || $value === '' || ($fields[$name][0] ?? null) !== $page) {
                    continue;
                }
                [, $kind, $at] = $fields[$name];
                $kind === 'boxes' ? self::boxes($pdf, $at, (string) $value) : self::text($pdf, $at, (string) $value, $kind === 'line');
            }
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /** @param  list<array{float,float,float,float}>  $boxes */
    private static function boxes(Mpdf $pdf, array $boxes, string $value): void
    {
        foreach (mb_str_split($value) as $i => $char) {
            if (isset($boxes[$i]) && trim($char) !== '') {
                self::text($pdf, $boxes[$i], $char, false);
            }
        }
    }

    /** Centred in the rectangle, made smaller when it is too long. */
    private static function text(Mpdf $pdf, array $r, string $text, bool $line): void
    {
        [$x0, $y0, $x1, $y1] = array_map(fn ($v) => $v * self::MM, $r);
        $width = $x1 - $x0;
        $style = $width < 13 && mb_strlen($text) > 6 ? '' : 'B';   // the bold is too wide for a narrow column
        $size = $line ? 9.0 : min(9.0, max(6.0, ($r[3] - $r[1]) * 0.7));
        do {
            $pdf->SetFont(self::FONT, $style, $size);
            $length = $pdf->GetStringWidth($text);
        } while ($length > $width - 0.6 && ($size -= 0.5) >= 4.5);

        // The baseline: just above the dots, or in the middle of the cell.
        $baseline = $line ? $y1 - ($r[3] - $r[1]) * self::DOTS * self::MM : ($y0 + $y1) / 2 + $size * 0.36 * self::MM;
        $pdf->SetTextColor(20, 40, 120);
        if (! preg_match('/\p{Arabic}/u', $text)) {
            $pdf->Text($x0 + max(0, ($width - $length) / 2), $baseline, $text);

            return;
        }
        // Arabic needs its letters joined: the HTML writer does it.
        $height = $size * 1.35 * self::MM;
        $pdf->WriteFixedPosHTML('<div dir="rtl" style="text-align:center;font-family:'.self::FONT.';font-weight:bold;line-height:1.35;color:#142878;font-size:'.$size.'pt;white-space:nowrap">'
            .e($text).'</div>', $x0 - 2, $baseline - $height * 0.76, $width + 4, $height * 1.6, 'visible');
    }
}
