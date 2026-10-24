function toggleTheme(){

document.body.classList.toggle("dark");

/* Save theme */

if(document.body.classList.contains("dark")){
localStorage.setItem("theme","dark");
}else{
localStorage.setItem("theme","light");
}

}


/* Load saved theme */

window.onload = function(){

const theme = localStorage.getItem("theme");

if(theme === "dark"){
document.body.classList.add("dark");
}

}
