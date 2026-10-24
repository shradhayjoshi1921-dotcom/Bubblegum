/* ============================= */
/* Bubblegum Global Script */
/* ============================= */

/* ============================= */
/* Theme Toggle */
/* ============================= */

function toggleTheme() {
    document.body.classList.toggle("dark");

    if (document.body.classList.contains("dark")) {
        localStorage.setItem("theme", "dark");
    } else {
        localStorage.setItem("theme", "light");
    }
}

/* Load saved theme */
document.addEventListener("DOMContentLoaded", function () {
    const savedTheme = localStorage.getItem("theme");
    if (savedTheme === "dark") {
        document.body.classList.add("dark");
    }
});


/* ============================= */
/* Auto Scroll Chat */
/* ============================= */

function scrollToBottom() {
    const chatBox = document.getElementById("chat-box");
    if (chatBox) {
        chatBox.scrollTop = chatBox.scrollHeight;
    }
}


/* ============================= */
/* Enter Key Support */
/* ============================= */

function enableEnterKey(sendFunction) {
    const input = document.getElementById("message");

    if (input) {
        input.addEventListener("keypress", function (e) {
            if (e.key === "Enter") {
                sendFunction();
            }
        });
    }
}


/* ============================= */
/* Notification Sound (Optional) */
/* ============================= */

function playNotificationSound() {
    const audio = new Audio("notification.mp3"); // optional file
    audio.play().catch(() => {});
}


/* ============================= */
/* Message Builder */
/* ============================= */

function createMessageElement(sender, message, isOwn) {
    const msgDiv = document.createElement("div");
    msgDiv.classList.add("message");

    if (isOwn) {
        msgDiv.classList.add("sent");
    } else {
        msgDiv.classList.add("received");
    }

    msgDiv.innerHTML = "<strong>" + sender + "</strong><br>" + message;

    return msgDiv;
}
