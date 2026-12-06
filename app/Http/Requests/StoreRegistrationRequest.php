<?php

namespace App\Http\Requests;

use App\Support\FakePaymentEnvironment;
use App\Models\Course;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * When an authenticated user submits a registration, silently fill any
     * missing fields from their profile so the form can be pre-populated
     * (or omitted entirely by the frontend).
     */
    protected function prepareForValidation(): void
    {
        // Inject course_id from route binding — validation runs before the controller body,
        // so the controller's $request->merge() is always too late.
        $routeCourse = $this->route('course');
        if ($routeCourse && ! $this->input('course_id')) {
            $this->merge([
                'course_id' => $routeCourse instanceof Course ? $routeCourse->id : $routeCourse,
            ]);
        }

        $user = $this->user();
        if ($user) {
            $this->merge([
                'full_name' => $this->input('full_name') ?: $user->name,
                'email'     => $this->input('email')     ?: $user->email,
                'phone'     => $this->input('phone')     ?: $user->phone,
                'city'      => $this->input('city')      ?: $user->city,
                'country'   => $this->input('country')   ?: $user->country,
            ]);
        }

    }

    public function rules(): array
    {
        return [
            'course_id'        => ['required', 'exists:courses,id'],
            'full_name'        => ['required', 'string', 'max:255'],
            // Guests still provide a contact number. Authenticated students may
            // enroll immediately and complete their profile progressively.
            'phone'            => [Rule::requiredIf(fn () => $this->user() === null), 'nullable', 'string', 'max:30'],
            'email'            => ['required', 'email', 'max:255'],
            'city'             => ['nullable', 'string', 'max:255'],
            'country'          => ['nullable', 'string', 'max:100'],
            'country_code'     => ['nullable', 'string', 'max:10'],
            'phone_country_code' => ['nullable', 'string', 'max:10'],
            'gender'           => ['nullable', 'string', 'max:50'],
            'notes'            => ['nullable', 'string', 'max:2000'],
            'registration_code' => ['nullable', 'string', 'max:100'],
            'payment_provider' => ['nullable', 'in:stripe,paypal,fake'],
            'receipt'          => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
            // round 7: where the registration came from; never refused, an unknown value is stored as NULL (RegistrationSource::normalize)
            'source'           => ['nullable'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if (($this->input('payment_provider')) === 'fake' && ! FakePaymentEnvironment::allowed()) {
                $v->errors()->add(
                    'payment_provider',
                    'The fake payment provider is only available in the local application environment.'
                );
            }
        });
    }
}
