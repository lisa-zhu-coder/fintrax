<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyBusiness;
use App\Models\Store;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RoleSeeder::class);
        $this->call(WorkforceAbsenceTypeSeeder::class);

        // Tiendas
        $luzDelTajo = Store::create([
            'name' => 'Miramira - Luz del Tajo',
            'slug' => 'luz_del_tajo',
        ]);

        $maquinista = Store::create([
            'name' => 'Miramira - Maquinista',
            'slug' => 'maquinista',
        ]);

        $puertoVenecia = Store::create([
            'name' => 'Miramira - Puerto Venecia',
            'slug' => 'puerto_venecia',
        ]);

        $xanadu = Store::create([
            'name' => 'Miramira - Xanadu',
            'slug' => 'xanadu',
        ]);

        // Empresa
        Company::create([
            'name' => 'Miramira',
            'cif' => '',
            'fiscal_street' => '',
            'fiscal_postal_code' => '',
            'fiscal_city' => '',
            'fiscal_email' => '',
        ]);

        // Negocios
        CompanyBusiness::create([
            'name' => 'Miramira - Luz del Tajo',
            'slug' => 'luz_del_tajo',
            'street' => '',
            'postal_code' => '',
            'city' => '',
            'email' => '',
        ]);

        CompanyBusiness::create([
            'name' => 'Miramira - Maquinista',
            'slug' => 'maquinista',
            'street' => '',
            'postal_code' => '',
            'city' => '',
            'email' => '',
        ]);

        CompanyBusiness::create([
            'name' => 'Miramira - Puerto Venecia',
            'slug' => 'puerto_venecia',
            'street' => '',
            'postal_code' => '',
            'city' => '',
            'email' => '',
        ]);

        CompanyBusiness::create([
            'name' => 'Miramira - Xanadu',
            'slug' => 'xanadu',
            'street' => '',
            'postal_code' => '',
            'city' => '',
            'email' => '',
        ]);
    }
}
