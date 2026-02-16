<?php
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('master-slip.{id}', function ($user, $id) {
    // Optional: authorize only owner
    return true;
});
