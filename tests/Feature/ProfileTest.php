<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
	config([
		'database.default' => 'sqlite',
		'database.connections.sqlite.url' => null,
		'database.connections.sqlite.database' => ':memory:',
		'image.driver' => GdDriver::class,
	]);

	$this->artisan('migrate')->assertSuccessful();
});

function pngPicture(): string
{
	$file = UploadedFile::fake()->image('picture.png', 40, 30);

	return (string) file_get_contents($file->getRealPath());
}

function pngChunk(string $type, string $data): string
{
	return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function pngWithoutPixels(int $width, int $height): string
{
	return "\x89PNG\r\n\x1a\n" . pngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . pngChunk('IEND', '');
}

function gifOfTwoFrames(): string
{
	return pack('H*', '47494638396101000100800000ffffff000000' . str_repeat('21f904000a0000002c0000000001000100000202440100', 2) . '3b');
}

function bmpPicture(): string
{
	return 'BM' . pack('VvvV', 58, 0, 0, 54) . pack('VVVvvVVVVVV', 40, 1, 1, 1, 24, 0, 4, 2835, 2835, 0, 0) . "\x00\x00\xFF\x00";
}

function dataUri(string $bytes, string $type = 'image/png'): string
{
	return 'data:' . $type . ';base64,' . base64_encode($bytes);
}

it('returns 401 to a guest', function () {
	$this->postJson('/user/profile', ['name' => 'Ana'])
		->assertUnauthorized();
});

it('stores an uploaded picture as a 300 by 300 JPEG', function () {
	Storage::fake();
	$user = User::factory()->create();

	$this->actingAs($user)
		->post('/user/profile', [
			'name' => 'Ana Novak',
			'avatar_file' => UploadedFile::fake()->image('avatar.png', 400, 300),
		], ['Accept' => 'application/json'])
		->assertOk();

	$user->refresh();

	expect($user->name)->toBe('Ana Novak');
	expect(Storage::allFiles())->toBe(['avatars/' . $user->avatar]);
	expect(getimagesizefromstring(Storage::get('avatars/' . $user->avatar)))->toMatchArray([300, 300, IMAGETYPE_JPEG]);
});

it('stores a picture sent as base64 text in place of the previous one', function (string $text) {
	Storage::fake();
	Storage::put('avatars/current.jpg', 'current');
	$user = User::factory()->create(['avatar' => 'current.jpg']);

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_base64' => $text])
		->assertOk();

	$avatar = $user->fresh()->avatar;

	expect($avatar)->toBeString()->toEndWith('.jpg');
	expect(Storage::allFiles())->toBe(['avatars/' . $avatar]);
	expect(getimagesizefromstring(Storage::get('avatars/' . $avatar)))->toMatchArray([300, 300, IMAGETYPE_JPEG]);
})->with([
	'a data URI' => fn () => dataUri(pngPicture()),
	'bare base64, as the mobile app sends it' => fn () => base64_encode(pngPicture()),
	'base64 broken into lines' => fn () => chunk_split(base64_encode(pngPicture())),
]);

it('removes the avatar', function () {
	Storage::fake();
	Storage::put('avatars/current.jpg', 'current');
	$user = User::factory()->create(['avatar' => 'current.jpg']);

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_remove' => true])
		->assertOk();

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe([]);
});

it('returns 422 and stores nothing when the avatar text is a path or an address', function (string $address) {
	Storage::fake();
	Storage::put('elsewhere/secret.png', pngPicture());
	Storage::put('avatars/current.jpg', 'current');
	$user = User::factory()->create(['avatar' => 'current.jpg']);

	$this->actingAs($user)
		->postJson('/user/profile', [
			'avatar_base64' => sprintf($address, str_replace('\\', '/', Storage::path('elsewhere/secret.png'))),
		])
		->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_base64' => 'The avatar must be a valid image.']);

	expect($user->fresh()->avatar)->toBe('current.jpg');
	expect(Storage::allFiles('avatars'))->toBe(['avatars/current.jpg']);
})->with([
	'the path of a picture on the server' => '%s',
	'a file:// address' => 'file://%s',
	'an http:// address' => 'http://127.0.0.1:1/avatar.png',
	'a php:// wrapper' => 'php://filter/resource=%s',
]);

it('returns 422 on the mobile route when the avatar text is the path of a picture on the server', function () {
	Storage::fake();
	Storage::put('elsewhere/secret.png', pngPicture());
	$user = User::factory()->create();
	Sanctum::actingAs($user);

	$this->postJson('/api/mobile/v1/user/profile', [
		'avatar_base64' => Storage::path('elsewhere/secret.png'),
	], [config('mobile.header') => '1'])
		->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_base64' => 'The avatar must be a valid image.']);

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles('avatars'))->toBe([]);
});

it('returns 422 without connecting anywhere when the avatar text is an ftp:// address', function () {
	Storage::fake();
	$user = User::factory()->create();
	$listener = stream_socket_server('tcp://127.0.0.1:0');
	$timeout = ini_set('default_socket_timeout', '1');

	$response = $this->actingAs($user)
		->postJson('/user/profile', [
			'avatar_base64' => 'ftp://' . stream_socket_get_name($listener, false) . '/pub/avatar.png',
		]);

	$connection = @stream_socket_accept($listener, 0);
	ini_set('default_socket_timeout', (string) $timeout);
	fclose($listener);

	$response->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_base64' => 'The avatar must be a valid image.']);
	expect($connection)->toBeFalse();
});

it('returns 422 and stores nothing when the avatar text is not a picture of an allowed type', function (string $text) {
	Storage::fake();
	Storage::put('avatars/current.jpg', 'current');
	$user = User::factory()->create(['avatar' => 'current.jpg']);

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_base64' => $text])
		->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_base64' => 'The avatar must be a valid image.']);

	expect($user->fresh()->avatar)->toBe('current.jpg');
	expect(Storage::allFiles())->toBe(['avatars/current.jpg']);
})->with([
	'base64 of a text' => fn () => base64_encode('a text, not a picture'),
	'a data URI of a text' => fn () => dataUri('a text, not a picture'),
	'base64 of an SVG' => fn () => base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'),
	'a data URI that is not base64' => fn () => 'data:image/png;base64,!!!',
	'a data URI of a type that is not allowed' => fn () => dataUri(pngPicture(), 'text/plain'),
	'a BMP picture named a PNG' => fn () => dataUri(bmpPicture()),
	'a PNG without its pixels' => fn () => dataUri(pngWithoutPixels(1, 1)),
]);

it('returns 422 and stores nothing when the picture has more pixels than the server decodes', function (string $field) {
	Storage::fake();
	$user = User::factory()->create();

	$this->actingAs($user)
		->post('/user/profile', [
			$field => $field === 'avatar_file'
				? UploadedFile::fake()->createWithContent('huge.png', pngWithoutPixels(9000, 9000))
				: dataUri(pngWithoutPixels(9000, 9000)),
		], ['Accept' => 'application/json'])
		->assertUnprocessable()
		->assertJsonValidationErrors([$field => 'The image has 81 megapixels; upload one of at most 64 megapixels.']);

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe([]);
})->with([
	'as an upload' => 'avatar_file',
	'as text' => 'avatar_base64',
]);

it('returns 422 and stores nothing when a picture sent as text is larger than 20 MB', function () {
	Storage::fake();
	$user = User::factory()->create();

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_base64' => dataUri(pngPicture() . str_repeat("\0", 20480 * 1024))])
		->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_base64' => 'The image may not be larger than 20MB.']);

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe([]);
});

it('returns 422 and stores nothing when the picture is animated', function (string $field) {
	Storage::fake();
	$user = User::factory()->create();

	$this->actingAs($user)
		->post('/user/profile', [
			$field => $field === 'avatar_file'
				? UploadedFile::fake()->createWithContent('animated.gif', gifOfTwoFrames())
				: dataUri(gifOfTwoFrames(), 'image/gif'),
		], ['Accept' => 'application/json'])
		->assertUnprocessable()
		->assertJsonValidationErrors([$field => 'The image is animated; upload a still one.']);

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe([]);
})->with([
	'as an upload' => 'avatar_file',
	'as text' => 'avatar_base64',
]);

it('returns 422 and changes nothing when an uploaded picture cannot be decoded', function () {
	Storage::fake();
	$user = User::factory()->create(['name' => 'Ana']);

	$this->actingAs($user)
		->post('/user/profile', [
			'name' => 'Changed',
			'avatar_file' => UploadedFile::fake()->createWithContent('broken.png', pngWithoutPixels(1, 1)),
		], ['Accept' => 'application/json'])
		->assertUnprocessable()
		->assertJsonValidationErrors(['avatar_file' => 'The avatar must be a valid image.']);

	$user->refresh();

	expect($user->name)->toBe('Ana');
	expect($user->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe([]);
});

it('keeps the avatar when the client sends a file name for it', function (string $url, array $payload) {
	Storage::fake();
	Storage::put('avatars/current.jpg', 'current');
	Storage::put('avatars/another-users.jpg', 'another');
	$user = User::factory()->create(['avatar' => 'current.jpg']);

	$this->actingAs($user)
		->postJson($url, $payload)
		->assertOk();

	$user->refresh();

	expect($user->avatar)->toBe('current.jpg');
	expect($user->name)->toBe('Ana');
	expect(Storage::allFiles())->toBe(['avatars/another-users.jpg', 'avatars/current.jpg']);
})->with([
	'in the body' => ['/user/profile', ['name' => 'Ana', 'avatar' => 'another-users.jpg']],
	'in the query string' => ['/user/profile?avatar=another-users.jpg', ['name' => 'Ana']],
]);

it('leaves a file outside the avatars folder alone when a stored avatar name points at it', function (string $avatar) {
	Storage::fake();
	Storage::put('elsewhere/keep.txt', 'keep');
	$user = User::factory()->create(['avatar' => $avatar]);

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_remove' => true])
		->assertOk();

	expect($user->fresh()->avatar)->toBeNull();
	expect(Storage::allFiles())->toBe(['elsewhere/keep.txt']);
})->with([
	'with forward slashes' => '../elsewhere/keep.txt',
	'with backslashes' => '..\\elsewhere\\keep.txt',
]);

it('stores the picture when it is sent together with avatar_remove', function () {
	Storage::fake();
	$user = User::factory()->create();

	$this->actingAs($user)
		->postJson('/user/profile', ['avatar_remove' => true, 'avatar_base64' => dataUri(pngPicture())])
		->assertOk();

	$avatar = $user->fresh()->avatar;

	expect($avatar)->toBeString()->toEndWith('.jpg');
	expect(Storage::allFiles())->toBe(['avatars/' . $avatar]);
});
