<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class QuizAdmin extends Authenticatable
{
    public $timestamps = false;

    protected $hidden = ['password', 'remember_token'];
}
