<?php
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientController;
use App\Models\Client;
use App\Http\Controllers\HostingController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\FinanceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
Route::get('/', fn () => redirect()->route('dashboard'));
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:15,1')->name('login.store');
});
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', fn () => Inertia::render('Dashboard', ['activeClients'=>Schema::hasTable('clients') ? Client::where('status','active')->count() : null,'hostingCount'=>Schema::hasTable('hosting_accounts') ? DB::table('hosting_accounts')->count() : null,'domainCount'=>Schema::hasTable('hosting_domains') ? DB::table('hosting_domains')->count() : null,'monthlyRecurring'=>ServiceController::monthly()]))->name('dashboard');
    Route::get('/clientes', [ClientController::class, 'index'])->name('clients.index');
    Route::post('/clientes', [ClientController::class, 'store'])->name('clients.store');
    Route::put('/clientes/{client}', [ClientController::class, 'update'])->name('clients.update');
    Route::get('/hospedagens',[HostingController::class,'index'])->name('hosting.index');
    Route::get('/dominios',[HostingController::class,'index'])->name('domains.index');
    Route::post('/hospedagens/sincronizar',[HostingController::class,'sync'])->middleware('throttle:3,1')->name('hosting.sync');
    Route::put('/dominios/{domain}/cliente',[HostingController::class,'link'])->whereNumber('domain')->name('domains.link');
    Route::get('/servicos',[ServiceController::class,'index'])->name('services.index');
    Route::post('/servicos',[ServiceController::class,'store']);
    Route::put('/servicos/{id}',[ServiceController::class,'update'])->whereNumber('id');
    Route::get('/contratos',[ServiceController::class,'index'])->name('contracts.index');
    Route::post('/contratos',[ServiceController::class,'attach']);
    Route::put('/contratos/{id}',[ServiceController::class,'updateContract'])->whereNumber('id');
    Route::get('/financeiro',[FinanceController::class,'index'])->name('finance.index');
    Route::post('/financeiro/gerar',[FinanceController::class,'generate'])->middleware('throttle:5,1');
    Route::post('/financeiro/{kind}',[FinanceController::class,'store'])->whereIn('kind',['receivables','expenses']);
    Route::post('/financeiro/{kind}/{id}/pagar',[FinanceController::class,'settle'])->whereIn('kind',['receivables','expenses'])->whereNumber('id');
    Route::post('/financeiro/{kind}/{id}/cancelar',[FinanceController::class,'cancel'])->whereIn('kind',['receivables','expenses'])->whereNumber('id');
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
});
