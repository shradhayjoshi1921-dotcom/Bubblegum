<?php
session_start();
require "db.php";
require "helpers.php";

$user1 = $_SESSION["user_id"];
$user2 = $_GET["user_id"];

$room_id = getOrCreateRoom($conn, $user1, $user2);

echo json_encode(["room_id" => $room_id]);
