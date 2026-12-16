<?php
namespace App\Http\Controllers;

use App\Services\AsaasBilling;
use Illuminate\Http\Request;
use RuntimeException;

class AsaasController
{
    public function create(Request $request, int $id, AsaasBilling $billing)
    {
        $data = $request->validate(['billing_type' => 'required|in:UNDEFINED,PIX,BOLETO,CREDIT_CARD']);
        return $this->run(fn () => $billing->create($id, $data['billing_type']));
    }

    public function refresh(int $id, AsaasBilling $billing)
    {
        return $this->run(fn () => $billing->refresh($id));
    }

    public function undo(Request $request, int $id, AsaasBilling $billing)
    {
        return $this->run(fn () => $billing->operate($id, 'undo', ['recorded_by' => $request->user()->id]));
    }

    private function run(callable $action)
    {
        try {
            $action();
            return back()->with('success', 'Solicitação processada. Confira o status de sincronização. O Sandbox não altera o caixa real.');
        } catch (RuntimeException $e) {
            return back()->withErrors(['finance' => $e->getMessage()]);
        }
    }
}
