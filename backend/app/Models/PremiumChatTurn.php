<?php
namespace App\Models;
class PremiumChatTurn extends \Illuminate\Database\Eloquent\Model { protected $guarded=['id'];
    public function user(){ return $this->belongsTo(User::class); }
}
