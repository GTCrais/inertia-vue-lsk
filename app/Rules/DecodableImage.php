<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Translation\PotentiallyTranslatedString;

class DecodableImage implements ValidationRule
{
	public const int MAX_PIXELS = 64_000_000;

	/**
	 * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
	 */
	public function validate(string $attribute, mixed $value, Closure $fail): void
	{
		$bytes = $this->bytes($value);
		$size = $bytes === null ? false : @getimagesizefromstring($bytes);

		if (!is_array($size)) {
			return;
		}

		$refusal = $this->refusal($bytes, $size[0], $size[1]);

		if ($refusal !== null) {
			$fail($refusal);
		}
	}

	public function refusal(string $bytes, int $width, int $height): ?string
	{
		if ($width * $height > self::MAX_PIXELS) {
			return 'The image has ' . (int) ceil($width * $height / 1_000_000) . ' megapixels; upload one of at most ' . intdiv(self::MAX_PIXELS, 1_000_000) . ' megapixels.';
		}

		return $this->frames($bytes) > 1 ? 'The image is animated; upload a still one.' : null;
	}

	protected function bytes(mixed $value): ?string
	{
		$path = $value instanceof UploadedFile ? $value->getRealPath() : false;

		return is_string($path) && is_file($path) ? (string) file_get_contents($path) : null;
	}

	protected function frames(string $bytes): int
	{
		return match (true) {
			str_starts_with($bytes, 'GIF8') => $this->gifFrames($bytes),
			str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => $this->pngFrames($bytes),
			str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => $this->webpFrames($bytes),
			default => 1,
		};
	}

	protected function gifFrames(string $bytes): int
	{
		$length = strlen($bytes);
		$offset = 13 + $this->gifColourTable(ord($bytes[10] ?? "\0"));
		$frames = 0;

		while ($offset < $length && $frames < 2) {
			$block = ord($bytes[$offset]);

			if ($block === 0x2C) {
				$frames++;
				$offset = $this->afterGifData($bytes, $offset + 11 + $this->gifColourTable(ord($bytes[$offset + 9] ?? "\0")));
			} else if ($block === 0x21) {
				$offset = $this->afterGifData($bytes, $offset + 2);
			} else {
				break;
			}
		}

		return max(1, $frames);
	}

	protected function gifColourTable(int $packed): int
	{
		return ($packed & 0x80) !== 0 ? 3 * (2 << ($packed & 0x07)) : 0;
	}

	protected function afterGifData(string $bytes, int $offset): int
	{
		$length = strlen($bytes);

		while ($offset < $length && ($size = ord($bytes[$offset])) !== 0) {
			$offset += $size + 1;
		}

		return $offset + 1;
	}

	protected function pngFrames(string $bytes): int
	{
		$length = strlen($bytes);

		for ($offset = 8; $offset + 12 <= $length; $offset += 12 + $size) {
			$size = unpack('N', $bytes, $offset)[1];
			$type = substr($bytes, $offset + 4, 4);

			if ($type === 'acTL') {
				return max(1, unpack('N', $bytes, $offset + 8)[1]);
			}

			if ($type === 'IDAT' || $type === 'IEND') {
				break;
			}
		}

		return 1;
	}

	protected function webpFrames(string $bytes): int
	{
		$length = strlen($bytes);
		$frames = 0;

		for ($offset = 12; $offset + 8 <= $length && $frames < 2; $offset += 8 + $size + ($size % 2)) {
			$size = unpack('V', $bytes, $offset + 4)[1];

			if (substr($bytes, $offset, 4) === 'ANMF') {
				$frames++;
			}
		}

		return max(1, $frames);
	}
}
