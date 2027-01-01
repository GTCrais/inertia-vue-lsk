<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class Base64Image implements ValidationRule
{
	public const int MAX_KILOBYTES = 20480;

	protected const array TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

	/**
	 * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
	 */
	public function validate(string $attribute, mixed $value, Closure $fail): void
	{
		$bytes = self::bytes($value);

		if ($bytes !== null && strlen($bytes) > self::MAX_KILOBYTES * 1024) {
			$fail('The image may not be larger than ' . intdiv(self::MAX_KILOBYTES, 1024) . 'MB.');

			return;
		}

		$size = $bytes === null ? false : @getimagesizefromstring($bytes);

		if (!is_array($size) || !in_array($size[2], self::TYPES, true)) {
			$fail('The avatar must be a valid image.');

			return;
		}

		$refusal = (new DecodableImage)->refusal($bytes, $size[0], $size[1]);

		if ($refusal !== null) {
			$fail($refusal);
		}
	}

	public static function bytes(mixed $value): ?string
	{
		if (!is_string($value)) {
			return null;
		}

		$bytes = base64_decode((string) preg_replace('#^data:image/(?:jpe?g|png|gif|webp);base64,#i', '', $value), true);

		return is_string($bytes) && $bytes !== '' ? $bytes : null;
	}
}
