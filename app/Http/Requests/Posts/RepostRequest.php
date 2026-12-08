<?php

namespace App\Http\Requests\Posts;

use App\Helpers\PostVisibility;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Share to Feed / edit a repost: the sharer's own message and who may see the repost. */
class RepostRequest extends FormRequest
{
    public function authorize(): bool { return $this->user() !== null; }

    public function rules(): array
    {
        return [
            'caption' => ['nullable', 'string', 'max:5000'],
            'status'  => ['required', 'integer', 'in:' . implode(',', [PostVisibility::PRIVATE, PostVisibility::PUBLIC, PostVisibility::FRIENDS])],
        ];
    }

    public function messages(): array
    {
        return [
            'caption.max' => 'Your message can be up to 5000 characters.',
            'status.required' => 'Choose who can see your post.',
            'status.in' => 'Choose Public, Friends or Private.',
        ];
    }

    /** the same { success, message, errors } shape as the rest of the feed API */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors(),
        ], 422));
    }
}
