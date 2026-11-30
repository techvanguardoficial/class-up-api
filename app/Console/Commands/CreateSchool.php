<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\SchoolType;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Cria escola e admin pela linha de comando.
 *
 * Substitui o registro publico com papel de admin: a primeira escola de
 * uma instalacao nasce aqui, e dali em diante um admin convida os demais.
 */
class CreateSchool extends Command
{
    protected $signature = 'school:create
                            {--name= : Nome da escola}
                            {--admin-email= : E-mail do admin}
                            {--admin-name= : Nome do admin}
                            {--admin-last-name= : Sobrenome do admin}
                            {--password= : Senha do admin (gerada se omitida)}
                            {--school-type= : ID do tipo de escola}
                            {--phone= : Telefone da escola}';

    protected $description = 'Cria uma escola com seu usuario admin';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Nome da escola');
        $email = $this->option('admin-email') ?: $this->ask('E-mail do admin');
        $adminName = $this->option('admin-name') ?: $this->ask('Nome do admin');
        $adminLastName = $this->option('admin-last-name') ?: $this->ask('Sobrenome do admin');

        if (User::withTrashed()->where('email', $email)->exists()) {
            $this->error("Ja existe usuario com o e-mail {$email}.");

            return self::FAILURE;
        }

        $schoolTypeId = $this->option('school-type');

        if ($schoolTypeId && ! SchoolType::whereKey($schoolTypeId)->exists()) {
            $this->error("Tipo de escola {$schoolTypeId} nao encontrado.");

            return self::FAILURE;
        }

        $password = $this->option('password') ?: Str::password(14);
        $generated = ! $this->option('password');

        [$school, $admin] = DB::transaction(function () use (
            $name,
            $email,
            $adminName,
            $adminLastName,
            $password,
            $schoolTypeId
        ) {
            $admin = User::create([
                'name' => $adminName,
                'last_name' => $adminLastName,
                'email' => $email,
                'password' => Hash::make($password),
                'role' => 'admin',
            ]);

            // Criado pela operacao: nao faz sentido exigir confirmacao.
            $admin->markEmailAsVerified();

            $school = School::create([
                'name' => $name,
                'phone' => $this->option('phone'),
                'school_type_id' => $schoolTypeId,
                'owner_id' => $admin->id,
                'slug' => School::uniqueSlug($name),
                'invite_code' => School::uniqueInviteCode(),
                'active' => true,
            ]);

            $admin->update(['school_id' => $school->id]);

            return [$school, $admin->fresh()];
        });

        $this->info("Escola criada: {$school->name} (id {$school->id}, slug {$school->slug})");
        $this->line("Codigo de convite de responsavel: {$school->invite_code}");
        $this->line("Admin: {$admin->email}");

        if ($generated) {
            $this->warn("Senha gerada: {$password}");
            $this->line('Troque a senha no primeiro acesso.');
        }

        return self::SUCCESS;
    }
}
