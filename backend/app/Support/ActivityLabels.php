<?php

namespace App\Support;

/** French words of the activity reports, for paper and spreadsheets. Arabic comes from resources/print/ar.php. */
final class ActivityLabels
{
    public const TITLES = [
        'customers' => 'RAPPORT DES CLIENTS', 'suppliers' => 'RAPPORT DES FOURNISSEURS', 'employees' => 'RAPPORT DU PERSONNEL', 'production' => 'RAPPORT DE PRODUCTION',
        'maintenance' => 'RAPPORT DE MAINTENANCE', 'parts' => 'PIÈCES DE RECHANGE UTILISÉES', 'remarks' => 'RAPPORT DES REMARQUES ET RÉCLAMATIONS', 'demand' => 'PLANIFICATION DE LA DEMANDE',
        'tracking' => 'SUIVI DES COMMANDES EN COURS', 'kpi' => 'INDICATEURS DE PERFORMANCE',
    ];

    public const COLUMNS = [
        'name' => 'Nom', 'orders' => 'Commandes', 'revenue' => 'CA hors TVA', 'returns' => 'Retours', 'average' => 'Vente moyenne', 'last_date' => 'Dernier achat', 'balance' => 'Solde dû', 'overdue' => 'En retard',
        'complaints' => 'Réclamations', 'amount' => 'Montant', 'on_time' => "Livré à temps", 'delay_days' => 'Retard moyen (jours)', 'late_now' => 'Commandes en retard', 'returned' => 'Retourné', 'return_rate' => 'Taux de retour',
        'code' => 'Matricule', 'department' => 'Service', 'days_present' => 'Jours présents', 'hours' => 'Heures', 'overtime' => 'Heures supplémentaires', 'late_hours' => 'Heures de retard', 'absences' => 'Absences (jours)',
        'leave_days' => 'Congés (jours)', 'made' => 'Unités produites', 'reports' => 'Rapports envoyés', 'remarks' => 'Remarques', 'number' => 'Numéro', 'product' => 'Produit', 'planned' => 'Prévu', 'good' => 'Produit bon',
        'scrap' => 'Rebut', 'scrap_rate' => 'Taux de rebut', 'material' => 'Matières', 'labour' => "Main-d'œuvre", 'overhead' => 'Frais généraux', 'cost' => 'Coût total', 'unit_cost' => 'Coût unitaire', 'standard' => 'Coût prévu',
        'planned_end' => 'Fin prévue', 'status' => 'État', 'breakdowns' => 'Pannes', 'services' => 'Entretiens', 'open' => 'En cours', 'days_stopped' => "Jours d'arrêt", 'repair_hours' => 'Réparation moyenne (heures)',
        'parts_cost' => 'Pièces', 'other_cost' => 'Autres frais', 'sku' => 'Référence', 'used' => 'Quantité utilisée', 'in_stock' => 'En stock', 'min_level' => 'Minimum', 'subject' => 'Sujet', 'kind' => 'Type', 'total' => 'Total',
        'late' => 'En retard', 'resolved' => 'Traitées', 'days' => 'Délai moyen (jours)', 'monthly' => 'Consommation par mois', 'trend' => 'Tendance', 'forecast' => 'Besoin prévu', 'production' => 'Pour la production',
        'incoming' => 'En arrivage', 'coverage' => 'Couverture (jours)', 'to_get' => 'À commander', 'how' => 'Comment', 'direction' => 'Sens', 'partner' => 'Tiers', 'date' => 'Date', 'expected' => 'Livraison prévue',
        'late_days' => 'Jours de retard', 'progress' => 'Avancement', 'state' => 'État', 'indicator' => 'Indicateur', 'value' => 'Cette période', 'before' => 'Période précédente', 'change' => 'Évolution', 'verdict' => 'Tendance',
    ];

    public const WORDS = [
        'wo_status' => ['draft' => 'Planifié', 'in_progress' => 'En cours', 'done' => 'Terminé', 'cancelled' => 'Annulé'],
        'subject' => ['customer' => 'Client', 'supplier' => 'Fournisseur', 'purchase' => 'Achat', 'product' => 'Produit', 'employee' => 'Employé', 'work_order' => 'Ordre de fabrication'],
        'kind' => ['remark' => 'Remarque', 'complaint' => 'Réclamation', 'suggestion' => 'Suggestion', 'praise' => 'Compliment', 'report' => 'Rapport de travail'],
        'remark_status' => ['open' => 'À traiter', 'in_progress' => 'En cours', 'resolved' => 'Traitée'],
        'priority' => ['low' => 'Basse', 'normal' => 'Normale', 'high' => 'Haute'],
        'how' => ['buy' => 'Acheter', 'make' => 'Fabriquer'],
        'direction' => ['in' => 'Achat', 'out' => 'Vente'],
        'verdict' => ['better' => 'Mieux', 'worse' => 'Moins bien', 'same' => 'Stable'],
        'state' => ['pending_approval' => 'À approuver', 'confirmed' => 'Confirmée', 'partial' => 'Reçue en partie', 'on_the_way' => 'En route', 'partly_sent' => 'Livrée en partie', 'to_send' => 'À expédier'],
        'kpi' => ['revenue' => "Chiffre d'affaires hors TVA", 'gross_margin' => 'Marge brute', 'net_profit' => 'Résultat net', 'sales_count' => 'Nombre de ventes', 'average_sale' => 'Vente moyenne hors TVA', 'return_share' => 'Part des retours clients',
            'supplier_on_time' => "Livraisons fournisseurs à temps", 'units_made' => 'Unités produites', 'scrap_share' => 'Taux de rebut', 'production_on_time' => "Production terminée à temps", 'breakdowns' => 'Pannes',
            'absence_rate' => "Taux d'absence", 'complaints' => 'Réclamations', 'complaint_days' => "Délai de réponse aux réclamations (jours)"],
        'card' => ['active_customers' => 'Clients actifs', 'revenue' => 'CA hors TVA', 'balance' => 'Solde dû', 'overdue' => 'En retard', 'purchases' => 'Achats', 'on_time' => 'Livré à temps', 'late_now' => 'Commandes en retard', 'returned' => 'Retourné',
            'employees' => 'Employés', 'hours' => 'Heures', 'absences' => 'Absences (jours)', 'leave_days' => 'Congés (jours)', 'made' => 'Unités produites', 'scrap_rate' => 'Taux de rebut', 'production_cost' => 'Coût de production',
            'production_on_time' => 'Production terminée à temps', 'breakdowns' => 'Pannes', 'days_stopped' => "Jours d'arrêt", 'maintenance_cost' => 'Coût de maintenance', 'parts_cost' => 'Pièces', 'parts_used' => 'Pièces différentes',
            'remarks' => 'Remarques', 'complaints' => 'Réclamations', 'open' => 'À traiter', 'resolution_days' => 'Délai moyen (jours)', 'to_buy' => 'Produits à acheter', 'to_make' => 'Produits à fabriquer', 'under_15_days' => 'Moins de 15 jours de stock',
            'expected_orders' => 'Commandes attendues', 'no_date' => 'Sans date prévue', 'orders_to_deliver' => 'Commandes à livrer', 'better' => 'En progrès', 'worse' => 'En recul'],
    ];

    /** Every French label, for the check that each has its Arabic. */
    public static function all(): array
    {
        return array_values(array_unique([...array_values(self::TITLES), ...array_values(self::COLUMNS), ...array_merge(...array_map('array_values', array_values(self::WORDS)))]));
    }

    /** One value as text. Words stay in French: the caller translates them. */
    public static function show(mixed $v, string $type, array $row = []): string
    {
        if ($type === 'mixed') {
            $type = $row['type'];
        }
        if ($v === null || $v === '') {
            return '—';
        }
        $trim = fn (int $d) => ($s = number_format((float) $v, $d, ',', ' ')) && str_contains($s, ',') ? rtrim(rtrim($s, '0'), ',') : $s;

        return match ($type) {
            'money' => number_format((float) $v, 3, ',', ' '),
            'int' => number_format((float) $v, 0, ',', ' '),
            'qty' => $trim(3),
            'percent' => $trim(1).' %',
            'change' => ((float) $v > 0 ? '+' : '').$trim(1).(($row['type'] ?? '') === 'percent' ? ' pts' : ' %'),
            'date' => \Carbon\Carbon::parse($v)->format('d/m/Y'),
            default => self::WORDS[$type][$v] ?? (string) $v,
        };
    }
}
