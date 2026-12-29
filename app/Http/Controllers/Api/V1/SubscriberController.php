<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\Subscriber;
use App\Rules\PhoneRules;
use App\Services\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriberController extends Controller
{
    public function __construct(private Subscriptions $subscriptions) {}

    /**
     * The agency website's subscribe form. Every accepted submission gets the same answer, so it
     * can't be used to find out which addresses are already on the list.
     */
    public function store(Request $request): JsonResponse
    {
        if (is_string($request->input('country'))) {
            $request->merge(['country' => strtoupper($request->input('country'))]);
        }

        $data = $request->validate([
            'full_name' => ['nullable', 'string', 'max:'.Subscriber::NAME_MAX_LENGTH],
            'email' => ['required', 'string', 'email', 'max:255'],
            'country' => ['nullable', 'string', 'size:2', 'exists:countries,iso2'],
            ...PhoneRules::for('mobile'),
        ]);

        $this->subscriptions->subscribe([
            'full_name' => $data['full_name'] ?? null,
            'email' => $data['email'],
            'country_id' => isset($data['country']) ? Country::query()->where('iso2', $data['country'])->value('id') : null,
            'mobile_dial_code' => $data['mobile_dial_code'] ?? null,
            'mobile_number' => $data['mobile_number'] ?? null,
        ]);

        return response()->json(['message' => 'Thank you — please check your email.'], 201);
    }
}
