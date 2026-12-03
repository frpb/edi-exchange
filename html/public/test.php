<?php
echo 'PHP Version: ' . PHP_VERSION . '<br>';
echo 'Loaded php.ini: ' . php_ini_loaded_file() . '<br>';
echo 'Sodium loaded: ';
var_dump(extension_loaded('sodium'));

echo 'Function exists: ';
var_dump(function_exists('sodium_crypto_generichash'));
