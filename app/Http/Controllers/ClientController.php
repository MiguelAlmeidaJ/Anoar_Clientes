<?php
namespace App\Http\Controllers;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
class ClientController
{
    public function index(Request $request) {
        $filters = $request->validate(['search'=>'nullable|string|max:150','status'=>'nullable|in:active,inactive,prospect']);
        if (!Schema::hasTable('clients')) {
            return Inertia::render('Clients', ['ready'=>false,'clients'=>['data'=>[], 'current_page'=>1,'last_page'=>1,'total'=>0,'prev_page_url'=>null,'next_page_url'=>null],'filters'=>$filters]);
        }
        $query = Client::query();
        if (!empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('company','like',$term)->orWhere('contact_name','like',$term)->orWhere('email','like',$term)->orWhere('phone','like',$term);
            });
        }
        if (!empty($filters['status'])) $query->where('status',$filters['status']);
        return Inertia::render('Clients', ['ready'=>true,'clients'=>$query->orderBy('company')->orderBy('id')->paginate(15)->withQueryString(),'filters'=>$filters]);
    }
    private function validated(Request $request): array {
        return $request->validate([
            'company'=>'required|string|max:150','contact_name'=>'required|string|max:150',
            'email'=>'nullable|email|max:255','phone'=>'nullable|string|max:40',
            'document'=>'nullable|string|max:40','status'=>'required|in:active,inactive,prospect',
            'notes'=>'nullable|string|max:5000',
        ]);
    }
    public function store(Request $request) {
        Client::create($this->validated($request));
        return redirect()->route('clients.index')->with('success','Cliente cadastrado.');
    }
    public function update(Request $request, Client $client) {
        $client->update($this->validated($request));
        return redirect()->route('clients.index')->with('success','Cliente atualizado.');
    }
}
