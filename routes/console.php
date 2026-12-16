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


Artisan::command('asaas:process-events {--limit=100}', function () {
    $api = app(\App\Services\Asaas::class);
    if (!$api->enabled()) {$this->error('Integração desativada/produção não autorizada.'); return 1;}
    $ids = \Illuminate\Support\Facades\DB::table('asaas_events')
        ->where('environment', $api->environment())->whereIn('status', ['pending', 'failed'])
        ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
        ->orderBy('id')->limit(max(1, min(1000, (int) $this->option('limit'))))->pluck('id');
    $failed = 0;
    foreach ($ids as $id) if (!app(\App\Services\AsaasEvents::class)->process($id)) $failed++;
    $this->info(count($ids).' evento(s), '.$failed.' falha(s). Consulte asaas_events para diagnóstico.');
    return $failed ? 1 : 0;
})->purpose('Processa e reprocessa eventos Asaas persistidos, com validação pela API');
