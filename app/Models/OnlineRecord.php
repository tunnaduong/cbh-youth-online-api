<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineRecord extends Model
{
  protected $table = 'cyo_online_record';
  protected $fillable = [
    'id',
    'max_online',
    'recorded_at',
    'total_visits',
    'today_visits',
    'today_date',
  ];
  public $timestamps = false;
}
