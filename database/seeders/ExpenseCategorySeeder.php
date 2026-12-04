<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use Illuminate\Database\Seeder;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            [
                'code' => 'SALAIRES',
                'name' => 'Salaires et primes',
                'description' => 'Rémunération du personnel, primes et charges salariales',
                'is_active' => true,
            ],
            [
                'code' => 'LOYER',
                'name' => 'Loyer et charges locatives',
                'description' => 'Loyer du local et charges liées à l’établissement',
                'is_active' => true,
            ],
            [
                'code' => 'FOURNITURES',
                'name' => 'Fournitures et consommables',
                'description' => 'Consommables d’exploitation et fournitures courantes',
                'is_active' => true,
            ],
            [
                'code' => 'PRODUITS_SOINS',
                'name' => 'Produits de soins et beauté',
                'description' => 'Produits utilisés pour les prestations et soins',
                'is_active' => true,
            ],
            [
                'code' => 'ELECTRICITE_EAU',
                'name' => 'Électricité et eau',
                'description' => 'Factures d’électricité et d’eau',
                'is_active' => true,
            ],
            [
                'code' => 'INTERNET_TELEPHONE',
                'name' => 'Internet et téléphonie',
                'description' => 'Abonnements internet, ligne fixe et mobile',
                'is_active' => true,
            ],
            [
                'code' => 'MAINTENANCE',
                'name' => 'Entretien et maintenance',
                'description' => 'Réparations, entretien des équipements et nettoyage',
                'is_active' => true,
            ],
            [
                'code' => 'MARKETING',
                'name' => 'Marketing et communication',
                'description' => 'Publicité, promotions et supports de communication',
                'is_active' => true,
            ],
            [
                'code' => 'TRANSPORT',
                'name' => 'Transport et déplacements',
                'description' => 'Déplacements professionnels, courses et carburant',
                'is_active' => true,
            ],
            [
                'code' => 'AUTRE',
                'name' => 'Autres dépenses',
                'description' => 'Dépenses diverses non classées',
                'is_active' => true,
            ],
        ];

        foreach ($categories as $category) {
            ExpenseCategory::query()->updateOrCreate(
                ['code' => $category['code']],
                $category
            );
        }
    }
}
