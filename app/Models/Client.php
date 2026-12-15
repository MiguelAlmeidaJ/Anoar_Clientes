<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Client extends Model
{
    protected $fillable = ['company','contact_name','email','phone','document','status','notes'];
}
