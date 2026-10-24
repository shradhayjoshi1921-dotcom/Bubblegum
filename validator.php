<?php

/* ============================= */
/* Username Validation */
/* ============================= */
function validateUsername($username) {

    $username = trim($username);

    if (empty($username)) {
        return "Username is required";
    }

    if (strlen($username) < 3 || strlen($username) > 20) {
        return "Username must be 3-20 characters";
    }

    if (!preg_match("/^[a-zA-Z0-9_]+$/", $username)) {
        return "Username can only contain letters, numbers and underscores";
    }

    return true;
}


/* ============================= */
/* Email Validation */
/* ============================= */
function validateEmail($email) {

    if (empty($email)) {
        return "Email is required";
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return "Invalid email format";
    }

    return true;
}


/* ============================= */
/* Password Validation */
/* ============================= */
function validatePassword($password) {

    if (empty($password)) {
        return "Password is required";
    }

    if (strlen($password) < 6) {
        return "Password must be at least 6 characters";
    }

    if (!preg_match("/[A-Z]/", $password)) {
        return "Password must contain at least one uppercase letter";
    }

    if (!preg_match("/[0-9]/", $password)) {
        return "Password must contain at least one number";
    }

    return true;
}


/* ============================= */
/* Message Validation */
/* ============================= */
function validateMessage($message) {

    $message = trim($message);

    if (empty($message)) {
        return "Message cannot be empty";
    }

    if (strlen($message) > 1000) {
        return "Message is too long";
    }

    return true;
}


/* ============================= */
/* File Validation */
/* ============================= */
function validateImageFile($file) {

    $allowed_types = ["image/jpeg", "image/png", "image/gif", "image/webp"];
    $max_size = 2 * 1024 * 1024; // 2MB

    if (!in_array($file["type"], $allowed_types)) {
        return "Invalid image type";
    }

    if ($file["size"] > $max_size) {
        return "Image size must be less than 2MB";
    }

    return true;
}


/* ============================= */
/* Generic Required Field */
/* ============================= */
function validateRequired($value, $fieldName) {

    if (empty(trim($value))) {
        return $fieldName . " is required";
    }

    return true;
}
