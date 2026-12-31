<?php

namespace App\Services;

use App\Http\Requests\PasswordUpdateRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Rules\Base64Image;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Laravel\Facades\Image;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileService
{
	public function update(ProfileUpdateRequest|PasswordUpdateRequest $request)
	{
		DB::transaction(function () use ($request) {
			$data = $request->validated();

			if ($data['password'] ?? null) {
				$data['password'] = Hash::make($data['password']);
			}

			$previousAvatar = $request->user()->avatar;
			$deletePreviousAvatar = false;

			$request->user()->update($data);
			$request->user()->refresh();

			if ($data['password'] ?? null) {
				$currentToken = $request->user()->currentAccessToken();

				$request->user()->tokens()
					->when($currentToken instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($currentToken->getKey()))
					->delete();
			}

			if ($avatarSource = ($data['avatar_file'] ?? $data['avatar_base64'] ?? null)) {
				$encoded = $this->decodeAvatar($avatarSource)
					->cover(300, 300)
					->fillTransparentAreas('#ffffff')
					->encode(new JpegEncoder(quality: 85));

				Storage::put('avatars/' . $data['avatar'], $encoded);

				$deletePreviousAvatar = true;
			} else if ($data['avatar_remove'] ?? null) {
				$deletePreviousAvatar = true;
			}

			if ($deletePreviousAvatar) {
				$this->optionallyDeleteAvatar($previousAvatar);
			}
		});
	}

	public function optionallyDeleteAvatar($filename)
	{
		if ($filename && !Str::contains($filename, ['/', '\\']) && Storage::exists('avatars/' . $filename)) {
			Storage::delete('avatars/' . $filename);
		}
	}

	protected function decodeAvatar(UploadedFile|string $source): ImageInterface
	{
		try {
			return $source instanceof UploadedFile
				? Image::decodeSplFileInfo($source)
				: Image::decodeBinary((string) Base64Image::bytes($source));
		} catch (DecoderException) {
			throw ValidationException::withMessages([
				($source instanceof UploadedFile ? 'avatar_file' : 'avatar_base64') => 'The avatar must be a valid image.'
			]);
		}
	}
}
