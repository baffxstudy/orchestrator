// app/Policies/MasterSlipPolicy.php
<?php

namespace App\Policies;

use App\Models\User;
use App\Models\MasterSlip;
use Illuminate\Auth\Access\Response;

class MasterSlipPolicy
{
    /**
     * Determine if the user can resolve a master slip.
     * This could check if user owns the slip, has correct permissions, etc.
     */
    public function resolve(User $user, MasterSlip $masterSlip): Response
    {
        // Example: Check if user owns the slip
        // In reality, you'd implement your business logic here
        $canResolve = $user->id === $masterSlip->user_id;
        
        return $canResolve
            ? Response::allow()
            : Response::deny('You do not have permission to resolve this slip.');
    }
}