<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerStoreCreditTransaction;
use App\Services\CustomerStoreCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminStoreCreditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search'=>['sometimes','string','max:120'],'currency_code'=>['sometimes','string','size:3'],'per_page'=>['sometimes','integer','min:1','max:100']]);
        return response()->json(CustomerStoreCreditTransaction::query()->with(['user:id,name,email','creator:id,name,email','order:id,order_number'])
            ->when($data['currency_code']??null,fn($q,$v)=>$q->where('currency_code',strtoupper($v)))
            ->when($data['search']??null,function($q,$term){$q->where(function($n)use($term){$n->where('description','like',"%{$term}%")->orWhereHas('user',fn($u)=>$u->where('email','like',"%{$term}%")->orWhere('name','like',"%{$term}%"));});})
            ->latest()->paginate($data['per_page']??25));
    }

    public function adjust(Request $request, CustomerStoreCreditService $credits): JsonResponse
    {
        $data=$request->validate(['user_id'=>['required','integer','exists:users,id'],'amount_minor'=>['required','integer','between:-100000000,100000000','not_in:0'],'currency_code'=>['required','string','size:3','regex:/^[A-Za-z]{3}$/'],'description'=>['required','string','max:255'],'idempotency_key'=>['required','string','max:128']]);
        try {
            $entry=$credits->adjust((int)$data['user_id'],(int)$data['amount_minor'],strtoupper($data['currency_code']),$data['description'],$data['idempotency_key'],(int)$request->user()->id);
        } catch (ValidationException $exception) { throw $exception; }
        return response()->json(['transaction'=>$entry,'balance_minor'=>$credits->balance((int)$data['user_id'],strtoupper($data['currency_code']))],$entry->wasRecentlyCreated?201:200);
    }
}
