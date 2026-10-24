<?php

function getOrCreateRoom($conn, $user1, $user2) {
    $u1 = min($user1, $user2);
    $u2 = max($user1, $user2);

    $stmt = $conn->prepare("SELECT id FROM rooms WHERE user1_id=? AND user2_id=?");
    $stmt->bind_param("ii", $u1, $u2);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) {
        $stmt->bind_result($room_id);
        $stmt->fetch();
        return $room_id;
    }

    $stmt = $conn->prepare("INSERT INTO rooms (user1_id, user2_id) VALUES (?,?)");
    $stmt->bind_param("ii", $u1, $u2);
    $stmt->execute();

    return $stmt->insert_id;
}
