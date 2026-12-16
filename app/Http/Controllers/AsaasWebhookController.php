<?php
namespace App\Http\Controllers;

use App\Services\Asaas;
use App\Services\AsaasEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AsaasWebhookController
{
    public function __invoke(Request $request, Asaas $api)
    {
        $token = config('asaas.webhook_token');
        abort_unless(is_string($token) && $token !== '' && hash_equals($token, (string) $request->header('asaas-access-token')), 401);
        abort_unless($api->enabled(), 503);
        abort_if(strlen($request->getContent()) > 262144, 413);
        $data = $request->validate([
            'id' => 'required|string|max:200', 'event' => 'required|string|max:80',
            'payment.id' => ['required', 'string', 'max:100', 'regex:/^pay_[a-zA-Z0-9_]+$/D'],
        ]);
        $env = $api->environment();
        $payload = ['id' => $data['id'], 'event' => $data['event'], 'payment' => ['id' => $data['payment']['id']]];
        DB::table('asaas_events')->insertOrIgnore([
            'environment' => $env, 'event_id' => $data['id'], 'event' => $data['event'],
            'payment_id' => $data['payment']['id'], 'payload' => json_encode($payload),
            'status' => in_array($data['event'], AsaasEvents::EVENTS, true) ? 'pending' : 'ignored',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $event = DB::table('asaas_events')->where('environment', $env)->where('event_id', $data['id'])->first();
        abort_unless($event && $event->event === $data['event'] && $event->payment_id === $data['payment']['id'], 409);
        return response()->json(['received' => true]);
    }
}
