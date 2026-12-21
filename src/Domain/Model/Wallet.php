<?php
declare(strict_types=1);

namespace Budgetcontrol\Stats\Domain\Model;

use Budgetcontrol\Library\Model\Currency;
use Budgetcontrol\Library\Model\Wallet as Model;

final class Wallet extends Model {

    protected $table = 'aggregated_balances';
    protected $hidden = ['opening_balance', 'payee_balance', 'goal_balance'];

    public function currency()
    {
       return $this->belongsTo(Currency::class, 'currency', 'id');
    }
    
}
