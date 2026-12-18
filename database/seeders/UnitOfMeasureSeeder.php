<?php

namespace Database\Seeders;

use App\Models\UnitOfMeasure;
use Illuminate\Database\Seeder;

/**
 * Global reference units of measure (Part 5.3/5.4): what pharmacy stock is
 * counted, packed and measured in. Rows are added by code and never changed,
 * so the deploy can re-run this safely.
 *
 * A drug's strength ("500mg", "125mg/5ml") is not its unit — that lives on
 * the product. These are for the quantities stock moves in.
 */
class UnitOfMeasureSeeder extends Seeder
{
    /**
     * @var list<array{0: string, 1: string, 2: bool}> [code, name, can be a base unit]
     */
    public const UOMS = [
        // Counted items and dose forms
        ['EA', 'Each', true],
        ['TAB', 'Tablet', true],
        ['CAP', 'Capsule', true],
        ['SUPP', 'Suppository', true],
        ['PESS', 'Pessary', true],
        ['LOZ', 'Lozenge', true],
        ['PATCH', 'Patch', true],
        ['DOSE', 'Dose', true],
        ['PUFF', 'Puff (actuation)', true],
        ['DROP', 'Drop', true],
        ['PCS', 'Piece', true],
        ['PAIR', 'Pair', true],

        // Containers and devices
        ['BOT', 'Bottle', true],
        ['VIAL', 'Vial', true],
        ['AMP', 'Ampoule', true],
        ['TUBE', 'Tube', true],
        ['SACH', 'Sachet', true],
        ['JAR', 'Jar', true],
        ['TIN', 'Tin', true],
        ['BAG', 'Bag', true],
        ['PFS', 'Pre-filled syringe', true],
        ['SYRINGE', 'Syringe', true],
        ['PEN', 'Pen', true],
        ['CARTRIDGE', 'Cartridge', true],
        ['INHALER', 'Inhaler', true],
        ['NEBULE', 'Nebule', true],
        ['ROLL', 'Roll', true],
        ['SET', 'Set', true],
        ['KIT', 'Kit', true],

        // Packs
        ['STRIP', 'Strip / blister', true],
        ['PACK', 'Pack', true],
        ['BOX', 'Box', true],
        ['CTN', 'Carton', false],
        ['DOZ', 'Dozen', false],

        // Weight
        ['MCG', 'Microgram', true],
        ['MG', 'Milligram', true],
        ['GM', 'Gram', true],
        ['KG', 'Kilogram', true],

        // Volume
        ['ML', 'Millilitre', true],
        ['L', 'Litre', true],

        // Length (dressings, tapes)
        ['CM', 'Centimetre', true],
        ['M', 'Metre', true],

        // Potency and amount of substance
        ['IU', 'International unit', true],
        ['MU', 'Million international units', true],
        ['MMOL', 'Millimole', true],
    ];

    public function run(): void
    {
        foreach (self::UOMS as [$code, $name, $isBaseCandidate]) {
            UnitOfMeasure::firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'is_base_candidate' => $isBaseCandidate]
            );
        }
    }
}
