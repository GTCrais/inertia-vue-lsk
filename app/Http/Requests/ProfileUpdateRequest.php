<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\DropsClientInput;
use App\Rules\Base64Image;
use App\Rules\DecodableImage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Ramsey\Uuid\Uuid;

class ProfileUpdateRequest extends FormRequest
{
	use DropsClientInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

	public function prepareForValidation()
	{
		$this->dropClientInput('avatar');

		if ($this->input('avatar_remove') === 'true') {
			$this->merge([
				'avatar_remove' => true
			]);
		}

		if ($this->input('avatar_remove') !== true) {
			$this->merge([
				'avatar_remove' => false
			]);
		}

		if ($this->file('avatar_file') || $this->input('avatar_base64')) {
			$this->merge([
				'avatar' => Uuid::uuid4()->toString() . '.jpg'
			]);
		} else if ($this->input('avatar_remove') === true) {
			$this->merge([
				'avatar' => null
			]);
		}
	}

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
			'name' => ['nullable', 'string', 'max:150'],
			'avatar_file' => ['nullable', 'image', 'max:20480', new DecodableImage],
			'avatar_base64' => ['nullable', 'string', new Base64Image],
			'avatar_remove' => ['boolean'],
			'avatar' => ['sometimes', 'nullable', 'string']
        ];
    }
}
