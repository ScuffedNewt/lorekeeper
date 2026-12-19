<?php

namespace App\Services;

use App\Models\Element\Typing;
use App\Models\Submission\Submission;
use App\Models\User\User;
use App\Services\Stat\StatManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LimitManager extends Service {
    /*
    |--------------------------------------------------------------------------
    | Limit Manager
    |--------------------------------------------------------------------------
    |
    | Handles the checking of limits on objects
    |
    */

    /**********************************************************************************************

        LIMITS

    **********************************************************************************************/

    /**
     * checks all limits on an object.
     *
     * @param mixed      $object
     * @param mixed      $is_unlock
     * @param mixed|null $data
     * @param mixed|null $logType
     * @param mixed|null $logData
     *
     * @return bool
     */
    public function checkLimits($object, $is_unlock = false, $data = null, $logType = null, $logData = null) {
        $limits = getLimits($object);
        if (!$limits || $limits->isEmpty()) {
            return true;
        }

        DB::beginTransaction();

        try {
            $user = Auth::user();
            if (!$user) {
                throw new \Exception('You must be logged in to complete this action.');
            }

            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $settings = $limits->first();
            if ($settings->is_unlocked && $user->unlockedLimits()->where('object_model', get_class($object))->where('object_id', $object->id)->lockForUpdate()->first()) {
                return $this->commitReturn(true);
            }

            if ($settings->is_unlocked && !$is_unlock && !$settings->is_auto_unlocked) {
                throw new \Exception(($object->displayName ?? $object->name).' requires manual unlocking!');
            }

            if ($is_unlock && !$settings->is_unlocked) {
                throw new \Exception('These requirements are checked each time you use this feature.');
            }

            $inventory = new InventoryManager;
            $itemCosts = [];
            $logData ??= 'Used in '.($object->displayName ?? $object->name).' limit requirements.';
            foreach ($limits as $limit) {
                $asset = $limit->limit;
                if (!$asset || ($limit->limit_type == 'currency' && !$asset->is_user_owned)) {
                    throw new \Exception('A requirement is currently unavailable.');
                }

                switch ($limit->limit_type) {
                    case 'prompt':
                        if (!$limit->quantity) {
                            continue 2;
                        }

                        // check at least quantity of prompts has been approved
                        if (Submission::where('user_id', $user->id)->where('status', 'Approved')->where('prompt_id', $limit->limit_id)->count() < $limit->quantity) {
                            throw new \Exception('You have not completed the prompt '.$asset->displayName.' enough times to complete this action.');
                        }
                        break;
                    case 'item':
                        if (!$limit->quantity) {
                            continue 2;
                        }

                        if ($user->items()->where('item_id', $limit->limit_id)->sum('count') < $limit->quantity) {
                            throw new \Exception('You do not have enough of the item '.$asset->displayName.' to complete this action.');
                        }

                        if ($limit->debit && $limit->quantity > 0) {
                            // key by item id
                            $quantity = ($itemCosts[$limit->limit_id]['quantity'] ?? 0) + $limit->quantity;
                            $stacks = $inventory->getDebitableStacks($user, $limit->limit_id, $quantity, true);
                            if (!$stacks) {
                                throw new \Exception('You do not have enough available copies of '.$asset->displayName.' to complete this action.');
                            }

                            $itemCosts[$limit->limit_id] = ['quantity' => $quantity, 'stacks' => $stacks];
                        }
                        break;
                    case 'currency':
                        if (!$limit->quantity) {
                            continue 2;
                        }

                        if (DB::table('user_currencies')->where('user_id', $user->id)->where('currency_id', $limit->limit_id)->lockForUpdate()->value('quantity') < $limit->quantity) {
                            throw new \Exception('You do not have enough '.$asset->displayName.' to complete this action.');
                        }

                        if ($limit->debit && $limit->quantity > 0) {
                            $service = new CurrencyManager;
                            if (!$service->debitCurrency($user, null, $logType ?? 'Limit Requirements', $logData, $asset, $limit->quantity)) {
                                foreach ($service->errors()->getMessages()['error'] as $error) {
                                    flash($error)->error();
                                }
                                throw new \Exception('Currency could not be removed.');
                            }
                        }
                        break;
                    case 'dynamic':
                        if (!$this->checkDynamicLimit($limit, $user)) {
                            throw new \Exception('You do not meet the requirements to complete this action.');
                        }
                        break;
                    case 'class':
                        if (!$data || !isset($data['character_ids']) || !count($data['character_ids'])) {
                            throw new \Exception('A character must be selected or attached to complete this action.');
                        }

                        $characters = $user->characters()->whereIn('id', $data['character_ids'])->get()->filter(function ($character) use ($limit) {
                            return $character->class_id == $limit->limit_id;
                        });

                        // < 1 just in case the creator forgot to set a limit quantity
                        if ($characters->count() < 1 || $characters->count() < $limit->quantity) {
                            throw new \Exception('You do not have enough characters of the class '.$limit->limit->name.' to complete this action.');
                        }
                        break;
                    case 'stat':
                        if (!$data || !isset($data['character_ids']) || !count($data['character_ids'])) {
                            throw new \Exception('A character must be selected or attached to complete this action.');
                        }

                        $characters = $user->characters()->whereIn('id', $data['character_ids'])->get()->filter(function ($character) use ($limit) {
                            return $character->stats()->where('stat_id', $limit->limit_id)->first()->current_count >= $limit->quantity;
                        });

                        if ($characters->count() < 1) {
                            throw new \Exception('You do not have enough characters with the required stat '.$limit->limit->name.' to complete this action.');
                        }

                        if ($limit->debit) {
                            $service = new StatManager;
                            foreach ($characters as $character) {
                                $stat = $character->stats()->where('stat_id', $limit->limit_id)->first();
                                $quantity = $stat->current_count - $limit->quantity;
                                if (!$service->editCharacterStatCurrentCount($stat, $character, $quantity, $logType ?? 'Limit Requirements', $logData ?? 'Used in '.$limit->object->displayName.' limit requirements.')) {
                                    foreach ($service->errors()->getMessages()['error'] as $error) {
                                        flash($error)->error();
                                    }
                                    throw new \Exception('Stats could not be removed from '.$character->displayName.'.');
                                }
                            }
                        }
                        break;
                    case 'character_level':
                        if (!$data || !isset($data['character_ids']) || !count($data['character_ids'])) {
                            throw new \Exception('A character must be selected or attached to complete this action.');
                        }

                        $characters = $user->characters()
                            ->whereIn('id', $data['character_ids'])
                            ->with(['level.previousLevel'])
                            ->get()
                            ->filter(fn ($character) => $character->level->meetsOrExceeds($limit->limit));

                        if ($characters->count() < 1) {
                            throw new \Exception('You do not have enough characters with the required level '.$limit->limit->level.' to complete this action.');
                        }
                        break;
                    case 'user_level':
                        if (!$user->level->level->meetsOrExceeds($limit->limit)) {
                            throw new \Exception(
                                'You do not meet the required level '.$limit->limit->level.' to complete this action.'
                            );
                        }
                        break;
                    case 'element':
                        if (!$data || !isset($data['character_ids']) || !count($data['character_ids'])) {
                            throw new \Exception('A character must be selected or attached to complete this action.');
                        }

                        $characters = $user->characters()->whereIn('id', $data['character_ids'])->get()->filter(function ($character) use ($limit) {
                            return Typing::where('typing_model', get_class($character->image))->where('typing_id', $character->image->id)->first()?->elements()?->where('id', $limit->limit_id)->count();
                        });

                        if ($characters->count() < 1) {
                            throw new \Exception('You do not have enough characters with the required element '.$limit->limit->name.' to complete this action.');
                        }
                        break;
                    default:
                        throw new \Exception('Limit type '.$limit->limit_type.' is not supported.');
                        break;
                }
            }

            foreach ($itemCosts as $cost) {
                foreach ($cost['stacks'] as $stack) {
                    if (!$inventory->debitStack($user, $logType ?? 'Limit Requirements', ['data' => $logData], $stack['stack'], $stack['quantity'])) {
                        throw new \Exception('Items could not be removed.');
                    }
                }
            }

            if ($settings->is_unlocked) {
                $user->unlockedLimits()->create([
                    'object_model' => get_class($object),
                    'object_id'    => $object->id,
                ]);
                // clear the unlocked limits relation so it will be reloaded next time
                $user->unsetRelation('unlockedLimits');
            }

            return $this->commitReturn(true);
        } catch (\Exception $e) {
            $this->setError('error', $e->getMessage());
        }

        return $this->rollbackReturn(false);
    }

    /**
     * checks a dynamic limit.
     *
     * @param mixed $limit
     * @param mixed $user
     */
    private function checkDynamicLimit($limit, $user) {
        try {
            return $limit->limit->evaluate();
        } catch (\Exception $e) {
            $this->setError('error', $e->getMessage());
        }
    }
}
