<?php
require_once "config.php";

/* ============================= */
/* Encrypt Data */
/* ============================= */

function encryptMessage($plainText) {

    $key = hash("sha256", ENCRYPTION_KEY);
    $iv = substr(hash("sha256", ENCRYPTION_KEY), 0, 16);

    $encrypted = openssl_encrypt(
        $plainText,
        ENCRYPTION_METHOD,
        $key,
        0,
        $iv
    );

    return base64_encode($encrypted);
}


/* ============================= */
/* Decrypt Data */
/* ============================= */

function decryptMessage($encryptedText) {

    $key = hash("sha256", ENCRYPTION_KEY);
    $iv = substr(hash("sha256", ENCRYPTION_KEY), 0, 16);

    $decrypted = openssl_decrypt(
        base64_decode($encryptedText),
        ENCRYPTION_METHOD,
        $key,
        0,
        $iv
    );

    return $decrypted;
}
?>
