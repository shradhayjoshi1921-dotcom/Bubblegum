let socket;
let reconnectInterval = 3000;
let isConnected = false;

function connectSocket(username) {

    if (isConnected) return;

    socket = new WebSocket("ws://localhost:8765");

    socket.onopen = function () {
        console.log("✅ Connected to Bubblegum WebSocket");
        isConnected = true;
    };

    socket.onmessage = function (event) {
        try {
            const data = JSON.parse(event.data);
            addMessageToChat(data.username, data.message, false);
        } catch (err) {
            console.error("Invalid message format", err);
        }
    };

    socket.onclose = function () {
        console.log("❌ WebSocket disconnected. Reconnecting...");
        isConnected = false;

        setTimeout(() => {
            connectSocket(username);
        }, reconnectInterval);
    };

    socket.onerror = function (error) {
        console.error("WebSocket error:", error);
    };
}

function sendSocketMessage(username, message) {

    if (!socket || socket.readyState !== WebSocket.OPEN) {
        console.error("Socket not connected");
        return;
    }

    const data = {
        username: username,
        message: message
    };

    socket.send(JSON.stringify(data));
}
