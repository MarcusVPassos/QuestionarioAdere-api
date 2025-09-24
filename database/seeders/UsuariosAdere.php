<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UsuariosAdere extends Seeder
{
    public function run(): void
    {
        // Vendedores (role=user)
        $usuarios = [
            ['name' => 'Matheus',      'role' => 'user'],
            ['name' => 'AnaPriscila',  'role' => 'user'],
        ];

        foreach ($usuarios as $u) {
            User::firstOrCreate(
                ['name' => $u['name']],
                [
                    'password' => Hash::make('Adere01@'),
                    'role'     => $u['role'],
                    'ativo'    => true,
                ]
            );
        }

        // Recepcionistas específicas (role=recepcao)
        $recepcionistas = [
            ['name' => 'Hellen',   'role' => 'recepcao'],
            ['name' => 'Danielle', 'role' => 'recepcao'],
        ];

        foreach ($recepcionistas as $r) {
            User::firstOrCreate(
                ['name' => $r['name']],
                [
                    'password' => Hash::make('Adere01@'),
                    'role'     => $r['role'],
                    'ativo'    => true,
                ]
            );
        }

        // Perfil genérico "Recepção"
        User::firstOrCreate(
            ['name' => 'Recepção'],
            [
                'password' => Hash::make('Adere01@'),
                'role'     => 'recepcao',
                'ativo'    => true,
            ]
        );

        // Perfil genérico "Diretoria  "
        User::firstOrCreate(
            ['name' => 'Diretoria'],
            [
                'password' => Hash::make('Adere01@'),
                'role'     => 'diretoria',
                'ativo'    => true,
            ]
        );
    }
}
