# ThumbHash for PHP

PHP port of [evanw/thumbhash](https://github.com/evanw/thumbhash), a very compact representation of an image
placeholder. Pure PHP, no extension required. Hashes are binary strings.

```php
use krbi\ThumbHash\ThumbHash;

// $rgba: binary string of width * height * 4 bytes (not premultiplied), image at most 100x100
$hash = ThumbHash::encode($width, $height, $rgba);
$base64 = base64_encode($hash);

$image = ThumbHash::decode($hash); // Image: ->width, ->height, ->rgba (about 32px on the longest side)
$color = ThumbHash::averageColor($hash); // ['r' => 0..1, 'g' => 0..1, 'b' => 0..1, 'a' => 0..1]
$ratio = ThumbHash::aspectRatio($hash); // approximate width / height
```

`encode()` throws `InvalidArgumentException` for images larger than 100x100 or a wrong buffer length. The decoding
methods throw `InvalidHash` when the hash is too short.

## Tests

The fixtures in `tests/fixtures/js-reference.json` were generated with the reference JavaScript implementation.

```
composer install
vendor/bin/phpunit
```

## License

MIT, see [LICENSE.md](LICENSE.md).
