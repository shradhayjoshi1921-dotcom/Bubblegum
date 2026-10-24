const form = document.getElementById("chat-form");
const messageInput = document.getElementById("message");
const chatBox = document.getElementById("chat-box");

/* LOAD MESSAGES */

function LoadMessages(){

fetch("get_messages.php")
.then(res => res.text())
.then(data => {

chatBox.innerHTML = data;
chatBox.scrollTop = chatBox.scrollHeight;

});

}

/* SEND MESSAGE */

form.addEventListener("submit", function(e){

e.preventDefault();

let message = messageInput.value.trim();

if(message === "") return;

fetch("send_message.php",{

method:"POST",

headers:{
"Content-Type":"application/x-www-form-urlencoded"
},

body:"message="+encodeURIComponent(message)

})

.then(res=>res.text())
.then(()=>{

messageInput.value="";
LoadMessages();

});

});

/* AUTO REFRESH */

setInterval(LoadMessages,1000);

LoadMessages();


/* 🌙 THEME TOGGLE */

const toggle = document.getElementById("theme-toggle");

if(toggle){

toggle.onclick = function(){

document.body.classList.toggle("dark");

};

}
