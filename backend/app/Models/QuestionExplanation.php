<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class QuestionExplanation extends Model {
    protected $guarded = ['id'];
    public function question() { return $this->belongsTo(Question::class); }
}
