<?php
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
Artisan::command('anoar:admin', function () {
    $name = $this->ask('Nome do administrador');
    $email = Str::lower(trim((string) $this->ask('E-mail')));
    $password = $this->secret('Senha (mínimo 12 caracteres)');
    $confirmation = $this->secret('Confirme a senha');
    $validator = Validator::make(['name'=>$name,'email'=>$email,'password'=>$password,'password_confirmation'=>$confirmation], [
        'name'=>'required|string|max:255', 'email'=>'required|email|max:255|unique:users,email',
        'password'=>'required|string|min:12|max:128|confirmed'
    ]);
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) $this->error($error);
        return 1;
    }
    User::create(['name'=>$name,'email'=>$email,'password'=>$password]);
    $this->info('Administrador criado. Acesse /login.');
    return 0;
})->purpose('Cria um administrador via terminal, sem cadastro público');
