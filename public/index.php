<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$isLoggedIn = !empty($_SESSION['user_id']);
$username   = (string)($_SESSION['username'] ?? '');
$primaryUrl = $isLoggedIn ? 'chat.php' : 'register.php';
$primaryText = $isLoggedIn ? 'Open Chat' : 'Get Started';
?>
<!doctype html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#070708">
<meta name="description" content="Bubblegum — simple, private, real-time messaging with a distinctive experience.">
<meta name="color-scheme" content="dark light">
<title>Bubblegum — Chat that feels alive</title>
<style>
:root{
  --bg:#070708;
  --bg-soft:#0d0d0f;
  --surface:rgba(255,255,255,.055);
  --surface-solid:#111113;
  --surface-hover:rgba(255,255,255,.085);
  --text:#f5f5f7;
  --muted:#9b9ba3;
  --muted-2:#6f7078;
  --line:rgba(255,255,255,.11);
  --line-strong:rgba(255,255,255,.17);
  --accent:#ff4da6;
  --accent-2:#ff86c4;
  --accent-soft:rgba(255,77,166,.09);
  --success:#6de7a6;
  --shadow:0 24px 80px rgba(0,0,0,.34);
  --ease:cubic-bezier(.16,1,.3,1);
  --ease-soft:cubic-bezier(.22,1,.36,1);
}
html[data-theme="light"]{
  --bg:#f6f6f4;
  --bg-soft:#ededeb;
  --surface:rgba(255,255,255,.72);
  --surface-solid:#fff;
  --surface-hover:rgba(255,255,255,.94);
  --text:#111114;
  --muted:#66666d;
  --muted-2:#8c8c92;
  --line:rgba(0,0,0,.10);
  --line-strong:rgba(0,0,0,.16);
  --accent:#e83d91;
  --accent-2:#ef70ae;
  --accent-soft:rgba(232,61,145,.075);
  --shadow:0 24px 70px rgba(20,20,30,.12);
}
*{box-sizing:border-box}
html{scroll-behavior:smooth;background:var(--bg)}
body{
  margin:0;
  color:var(--text);
  background:var(--bg);
  font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
  overflow-x:hidden;
  transition:background .45s var(--ease),color .45s var(--ease);
}
body::before{
  content:"";position:fixed;inset:0;z-index:-5;pointer-events:none;
  background:
    radial-gradient(circle at 50% -10%,var(--accent-soft),transparent 30%),
    linear-gradient(180deg,var(--bg),var(--bg-soft));
}
a{color:inherit;text-decoration:none}
button{font:inherit}
::selection{background:var(--accent);color:#fff}
.container{width:min(1160px,calc(100% - 36px));margin:auto}
.noise{position:fixed;inset:0;z-index:2000;pointer-events:none;opacity:.018;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='180' height='180'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.72' numOctaves='2'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E")}
.progress{position:fixed;z-index:1900;top:0;left:0;width:0;height:2px;background:linear-gradient(90deg,transparent,var(--accent),#fff,var(--accent));box-shadow:0 0 16px var(--accent)}

/* NAV */
.nav{position:fixed;z-index:1000;top:16px;left:0;right:0;padding:0 18px;pointer-events:none}
.nav-inner{
  width:min(1160px,100%);min-height:62px;margin:auto;padding:7px 8px 7px 13px;
  display:flex;align-items:center;gap:18px;justify-content:space-between;
  border:1px solid var(--line);border-radius:20px;
  background:color-mix(in srgb,var(--bg) 72%,transparent);
  backdrop-filter:blur(22px) saturate(125%);
  box-shadow:0 14px 45px rgba(0,0,0,.16),inset 0 1px 0 rgba(255,255,255,.08);
  pointer-events:auto;transition:.45s var(--ease);
}
.nav-inner.scrolled{transform:translateY(-3px) scale(.985);box-shadow:0 20px 60px rgba(0,0,0,.25),inset 0 1px 0 rgba(255,255,255,.1)}
.brand{display:flex;align-items:center;gap:10px;font-weight:900;letter-spacing:-.03em;white-space:nowrap}
.brand-mark{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;background:var(--surface-solid);border:1px solid var(--line-strong);box-shadow:inset 0 1px 0 rgba(255,255,255,.16),0 8px 22px rgba(0,0,0,.12)}
.brand-mark span{width:17px;height:17px;border:3px solid var(--accent);border-radius:50%;position:relative}
.brand-mark span::after{content:"";position:absolute;right:-5px;bottom:-4px;width:7px;height:7px;border-right:3px solid var(--accent);border-bottom:3px solid var(--accent);transform:skew(-18deg)}
.nav-links{display:flex;align-items:center;gap:2px}.nav-links a{padding:9px 12px;border-radius:11px;color:var(--muted);font-size:12px;font-weight:800;transition:.3s var(--ease)}
.nav-links a:hover{color:var(--text);background:var(--surface-hover);transform:translateY(-1px)}
.nav-actions{display:flex;align-items:center;gap:7px}
.icon-btn,.btn{border:1px solid var(--line);background:var(--surface);color:var(--text);cursor:pointer;transition:.38s var(--ease);box-shadow:0 8px 24px rgba(0,0,0,.10),inset 0 1px 0 rgba(255,255,255,.08)}
.icon-btn{width:40px;height:40px;border-radius:13px;display:grid;place-items:center}
.icon-btn:hover{transform:translateY(-3px) rotate(4deg);background:var(--surface-hover);box-shadow:0 14px 32px rgba(0,0,0,.17)}
.icon-btn svg{width:17px;height:17px}
.btn{--mx:0px;--my:0px;--lift:0px;min-height:42px;padding:0 15px;border-radius:13px;display:inline-flex;align-items:center;justify-content:center;gap:8px;font-size:12px;font-weight:900;transform:translate3d(var(--mx),var(--my),0) translateY(var(--lift));position:relative;overflow:hidden;isolation:isolate}
.btn::after{content:"";position:absolute;inset:-100% 30%;z-index:-1;background:linear-gradient(105deg,transparent 35%,rgba(255,255,255,.22) 50%,transparent 65%);transform:translateX(-120%) rotate(8deg);transition:transform .8s var(--ease)}
.btn:hover{--lift:-3px;transform:translate3d(var(--mx),var(--my),0) translateY(var(--lift));background:var(--surface-hover);border-color:var(--line-strong);box-shadow:0 15px 34px rgba(0,0,0,.18),inset 0 1px 0 rgba(255,255,255,.12)}
.btn:hover::after{transform:translateX(120%) rotate(8deg)}
.btn.primary{border-color:transparent;background:var(--accent);color:#fff;box-shadow:0 12px 34px color-mix(in srgb,var(--accent) 24%,transparent),inset 0 1px 0 rgba(255,255,255,.28)}
.btn.primary:hover{background:color-mix(in srgb,var(--accent) 88%,#000);box-shadow:0 18px 42px color-mix(in srgb,var(--accent) 28%,transparent),inset 0 1px 0 rgba(255,255,255,.3)}
.btn.large{min-height:50px;padding:0 20px;border-radius:15px;font-size:13px}

/* HERO */
.hero{min-height:185vh;position:relative}
.hero-sticky{position:sticky;top:0;height:100svh;min-height:650px;overflow:hidden;display:grid;place-items:center;isolation:isolate}
.hero-bg{position:absolute;inset:-15%;background:radial-gradient(circle at 50% 43%,var(--accent-soft),transparent 22%),radial-gradient(circle at 18% 30%,rgba(255,255,255,.035),transparent 24%),radial-gradient(circle at 85% 70%,rgba(255,255,255,.025),transparent 22%);will-change:transform}
.hero-grid{position:absolute;inset:-20%;opacity:.16;background-image:linear-gradient(rgba(255,255,255,.025) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.025) 1px,transparent 1px);background-size:80px 80px;mask-image:radial-gradient(circle at center,#000,transparent 66%);will-change:transform}
.hero-copy{position:absolute;z-index:30;top:44%;left:50%;width:min(850px,calc(100% - 36px));transform:translate(-50%,-50%);text-align:center;will-change:transform,opacity}
.eyebrow{display:inline-flex;align-items:center;gap:8px;padding:7px 10px;border:1px solid var(--line);border-radius:999px;background:var(--surface);backdrop-filter:blur(16px);color:var(--muted);font-size:10px;font-weight:900;letter-spacing:.13em;text-transform:uppercase}
.live-dot{width:6px;height:6px;border-radius:50%;background:var(--success);box-shadow:0 0 12px var(--success)}
.hero h1{margin:20px 0 15px;font-size:clamp(54px,8.7vw,116px);line-height:.88;letter-spacing:-.075em;font-weight:950}
.hero h1 span{background:linear-gradient(100deg,var(--text) 0 63%,var(--accent-2));-webkit-background-clip:text;background-clip:text;color:transparent}
.hero-copy p{max-width:590px;margin:auto;color:var(--muted);font-size:clamp(14px,1.5vw,17px);line-height:1.65}
.hero-actions{margin-top:25px;display:flex;justify-content:center;gap:8px;flex-wrap:wrap}
.hero-note{margin-top:14px;font-size:11px;color:var(--muted-2)}

/* SUBTLE CINEMATIC OBJECT */
.camera{position:absolute;z-index:15;inset:0;display:grid;place-items:center;pointer-events:none;perspective:1300px;will-change:transform}
.object-pointer{display:grid;place-items:center;will-change:transform}
.mask-wrap{position:relative;width:min(37vw,480px);aspect-ratio:1;opacity:.86;will-change:transform;filter:drop-shadow(0 42px 90px rgba(0,0,0,.32))}
.mask-aura{position:absolute;inset:-20%;border-radius:50%;background:radial-gradient(circle,var(--accent-soft),transparent 65%);filter:blur(28px)}
.mask{position:absolute;inset:0;border-radius:48% 48% 52% 52%;overflow:hidden;background:linear-gradient(145deg,#171719,#0a0a0b 70%);border:1px solid rgba(255,255,255,.16);box-shadow:inset 0 1px 0 rgba(255,255,255,.12),inset 0 -70px 100px rgba(0,0,0,.48),0 0 70px rgba(255,77,166,.045);transform:translateZ(20px)}
.mask::before{content:"";position:absolute;inset:-10%;background:linear-gradient(110deg,transparent 34%,rgba(255,255,255,.10) 47%,transparent 56%);transform:translateX(-70%);animation:sweep 7s var(--ease-soft) infinite}
.mask::after{content:"";position:absolute;inset:0;background:radial-gradient(circle at 50% 78%,var(--accent-soft),transparent 32%),repeating-radial-gradient(ellipse at center,transparent 0 17%,rgba(255,255,255,.025) 17.2% 17.35%,transparent 17.5% 30%);opacity:.75}
@keyframes sweep{0%,32%{transform:translateX(-70%)}65%,100%{transform:translateX(70%)}}
.eye{position:absolute;z-index:4;top:31%;width:30%;height:19%;background:linear-gradient(145deg,#fff,#d7d7dc);border:3px solid #050505;box-shadow:0 0 24px rgba(255,255,255,.12);}
.eye.left{left:11%;transform:rotate(19deg) skewX(-11deg);border-radius:65% 18% 58% 22%}.eye.right{right:11%;transform:rotate(-19deg) skewX(11deg);border-radius:18% 65% 22% 58%}
.eye::after{content:"";position:absolute;inset:10% 15%;background:#fff;clip-path:polygon(0 0,100% 35%,80% 100%,12% 78%)}
.mask-web{position:absolute;inset:0;opacity:.27;background:radial-gradient(ellipse at center,transparent 0 18%,#000 18.3% 18.7%,transparent 19% 31%,#000 31.3% 31.7%,transparent 32% 45%,#000 45.3% 45.7%,transparent 46%),linear-gradient(35deg,transparent 49.6%,#000 49.8% 50.2%,transparent 50.4%),linear-gradient(-35deg,transparent 49.6%,#000 49.8% 50.2%,transparent 50.4%);mask-image:radial-gradient(circle,#000 0 73%,transparent 74%)}
.reflection{position:absolute;z-index:12;top:70%;left:50%;width:min(37vw,480px);height:27%;transform:translateX(-50%);opacity:.2;pointer-events:none;overflow:hidden;mask-image:linear-gradient(to bottom,#000,transparent 76%)}
.reflection .mask{position:absolute;inset:0;transform:scaleY(-.62) translateY(-11%);transform-origin:top center;filter:blur(2.5px);opacity:.75}
.reflection-line{position:absolute;z-index:13;top:78%;left:50%;width:min(44vw,570px);height:1px;transform:translateX(-50%);background:linear-gradient(90deg,transparent,rgba(255,255,255,.13),var(--accent),rgba(255,255,255,.13),transparent);opacity:.3;filter:blur(.3px)}
.scroll-cue{position:absolute;z-index:40;left:50%;bottom:28px;transform:translateX(-50%);display:flex;flex-direction:column;align-items:center;gap:8px;color:var(--muted-2);font-size:10px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;transition:opacity .3s}
.scroll-cue i{width:1px;height:36px;background:linear-gradient(var(--accent),transparent);animation:pulseLine 1.8s ease-in-out infinite}@keyframes pulseLine{50%{transform:scaleY(.5);opacity:.45}}

/* SECTIONS */
.section{padding:125px 0}.section-head{max-width:650px;margin-bottom:46px}.kicker{color:var(--accent);font-size:11px;font-weight:900;letter-spacing:.16em;text-transform:uppercase}.section h2{margin:10px 0 14px;font-size:clamp(36px,5vw,64px);line-height:.98;letter-spacing:-.06em}.section-head p{margin:0;color:var(--muted);line-height:1.7;font-size:15px}
.preview{display:grid;grid-template-columns:1.08fr .92fr;gap:18px;align-items:stretch}
.panel{border:1px solid var(--line);border-radius:28px;background:var(--surface);box-shadow:var(--shadow),inset 0 1px 0 rgba(255,255,255,.08);backdrop-filter:blur(18px);overflow:hidden}
.chat-window{min-height:500px;display:flex;flex-direction:column}.chat-top{height:68px;padding:0 20px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--line)}.contact{display:flex;align-items:center;gap:11px}.avatar{width:38px;height:38px;border-radius:13px;background:linear-gradient(145deg,#26262b,#111);border:1px solid var(--line-strong);display:grid;place-items:center;font-weight:900}.online{width:7px;height:7px;border-radius:50%;background:var(--success);box-shadow:0 0 10px var(--success)}.chat-body{flex:1;padding:25px;display:flex;flex-direction:column;justify-content:flex-end;gap:11px;background:radial-gradient(circle at 80% 30%,var(--accent-soft),transparent 28%)}.bubble{max-width:68%;padding:12px 15px;border:1px solid var(--line);border-radius:17px;background:var(--surface-solid);font-size:13px;line-height:1.45;box-shadow:0 8px 25px rgba(0,0,0,.08)}.bubble.me{align-self:flex-end;background:var(--accent);border-color:transparent;color:#fff;border-bottom-right-radius:6px}.bubble.them{border-bottom-left-radius:6px}.chat-input{padding:13px;border-top:1px solid var(--line);display:flex;gap:8px}.fake-input{flex:1;border:1px solid var(--line);border-radius:13px;padding:11px 13px;color:var(--muted);font-size:12px;background:var(--surface)}
.value-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.value-card{min-height:244px;padding:24px;display:flex;flex-direction:column;justify-content:space-between}.value-icon{width:42px;height:42px;border-radius:14px;display:grid;place-items:center;background:var(--accent-soft);border:1px solid color-mix(in srgb,var(--accent) 20%,var(--line));color:var(--accent);font-weight:950}.value-card h3{margin:22px 0 8px;font-size:17px;letter-spacing:-.025em}.value-card p{margin:0;color:var(--muted);font-size:12px;line-height:1.65}
.trust{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-top:18px}.trust-item{padding:20px 21px;border-top:1px solid var(--line);color:var(--muted);font-size:12px}.trust-item strong{display:block;color:var(--text);margin-bottom:6px;font-size:13px}
.cta{padding:100px 0 125px}.cta-card{position:relative;overflow:hidden;padding:70px 35px;text-align:center;border:1px solid var(--line);border-radius:32px;background:radial-gradient(circle at 50% 0,var(--accent-soft),transparent 42%),var(--surface);box-shadow:var(--shadow),inset 0 1px 0 rgba(255,255,255,.09)}.cta-card::after{content:"";position:absolute;left:10%;right:10%;bottom:-80px;height:140px;background:var(--accent-soft);filter:blur(50px)}.cta-card>*{position:relative;z-index:1}.cta-card h2{margin:0 0 12px;font-size:clamp(38px,6vw,72px);letter-spacing:-.07em}.cta-card p{max-width:520px;margin:0 auto 26px;color:var(--muted);line-height:1.7;font-size:14px}
footer{padding:25px 0 40px;border-top:1px solid var(--line);color:var(--muted-2);font-size:11px}.footer-inner{display:flex;align-items:center;justify-content:space-between;gap:20px}.footer-links{display:flex;gap:18px}.footer-links a:hover{color:var(--text)}

.reveal{opacity:0;transform:translateY(25px);transition:opacity .8s var(--ease),transform .8s var(--ease)}.reveal.visible{opacity:1;transform:none}

@media(max-width:820px){
  .nav-links{display:none}.nav{top:10px;padding:0 10px}.nav-inner{min-height:58px;border-radius:17px}.brand-mark{width:36px;height:36px}.nav-actions .btn:not(.primary){display:none}
  .hero{min-height:155vh}.hero-sticky{min-height:600px}.hero-copy{top:42%}.hero h1{font-size:clamp(48px,14vw,82px)}.hero-copy p{font-size:14px}.mask-wrap,.reflection{width:min(62vw,390px)}.reflection{top:68%}.reflection-line{width:68vw;top:77%}
  .preview{grid-template-columns:1fr}.chat-window{min-height:440px}.value-grid{grid-template-columns:1fr 1fr}.trust{grid-template-columns:1fr}.section{padding:90px 0}
}
@media(max-width:520px){
  .container{width:min(100% - 24px,1160px)}.nav-inner{padding-left:9px}.brand span:last-child{display:none}.nav-actions{gap:5px}.icon-btn{width:38px;height:38px}.nav-actions .primary{padding:0 12px}
  .hero{min-height:145vh}.hero-sticky{min-height:570px}.hero-copy{top:39%;width:calc(100% - 26px)}.hero h1{font-size:clamp(46px,15vw,72px);letter-spacing:-.08em}.hero-copy p{font-size:13px}.hero-actions .btn{width:100%;max-width:250px}.mask-wrap,.reflection{width:72vw}.mask-wrap{opacity:.62}.reflection{top:66%;opacity:.15}.scroll-cue{bottom:18px}.section{padding:78px 0}.section h2{font-size:40px}.chat-body{padding:18px}.bubble{max-width:82%}.value-grid{grid-template-columns:1fr}.value-card{min-height:190px}.cta{padding:75px 0 90px}.cta-card{padding:55px 20px;border-radius:25px}.footer-inner{flex-direction:column;align-items:flex-start}.footer-links{flex-wrap:wrap}
}
@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}*,*::before,*::after{animation-duration:.001ms!important;animation-iteration-count:1!important;transition-duration:.001ms!important}.hero-bg,.hero-grid,.camera,.hero-copy{transform:none!important}.scroll-cue{display:none}}
</style>
</head>
<body>
<div class="noise"></div>
<div class="progress" id="progress"></div>

<nav class="nav" aria-label="Primary navigation">
  <div class="nav-inner" id="navInner">
    <a class="brand" href="index.php" aria-label="Bubblegum home">
      <span class="brand-mark" aria-hidden="true"><span></span></span>
      <span>Bubblegum</span>
    </a>
    <div class="nav-links">
      <a href="#experience">Experience</a>
      <a href="#features">Features</a>
      <a href="#about">About</a>
    </div>
    <div class="nav-actions">
      <button class="icon-btn" id="themeToggle" type="button" aria-label="Toggle theme" title="Toggle theme">
        <svg id="themeIcon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg>
      </button>
      <?php if ($isLoggedIn): ?>
        <a class="btn primary" href="<?= htmlspecialchars($primaryUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($primaryText, ENT_QUOTES, 'UTF-8') ?></a>
      <?php else: ?>
        <a class="btn" href="login.php">Login</a>
        <a class="btn primary" href="register.php">Join Bubblegum</a>
      <?php endif; ?>
    </div>
  </div>
</nav>

<main>
  <section class="hero" id="home">
    <div class="hero-sticky" id="heroSticky">
      <div class="hero-bg" id="heroBg"></div>
      <div class="hero-grid" id="heroGrid"></div>

      <div class="hero-copy" id="heroCopy">
        <div class="eyebrow"><span class="live-dot"></span> Real-time messaging</div>
        <h1>Chat that <span>feels alive.</span></h1>
        <p>Simple conversations, private connections and a beautifully focused chat experience — without the noise.</p>
        <div class="hero-actions">
          <a class="btn primary large magnetic" href="<?= htmlspecialchars($primaryUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($primaryText, ENT_QUOTES, 'UTF-8') ?> <span>↗</span></a>
          <a class="btn large magnetic" href="#experience">See the experience</a>
        </div>
        <div class="hero-note">Built for conversations, not distractions.</div>
      </div>

      <div class="camera" id="camera">
        <div class="object-pointer" id="objectPointer">
          <div class="mask-wrap" id="maskWrap">
            <div class="mask-aura"></div>
            <div class="mask">
              <div class="eye left"></div>
              <div class="eye right"></div>
              <div class="mask-web"></div>
            </div>
          </div>
        </div>
      </div>
      <div class="reflection" id="reflection">
        <div class="mask-wrap"><div class="mask"><div class="eye left"></div><div class="eye right"></div><div class="mask-web"></div></div></div>
      </div>
      <div class="reflection-line" id="reflectionLine"></div>
      <div class="scroll-cue" id="scrollCue">Scroll to explore<i></i></div>
    </div>
  </section>

  <section class="section" id="experience">
    <div class="container">
      <div class="section-head reveal">
        <div class="kicker">The experience</div>
        <h2>Everything you need.<br>Nothing you don't.</h2>
        <p>Bubblegum keeps the interface calm so your conversations can take the attention. The visual language is expressive; the product stays simple.</p>
      </div>
      <div class="preview">
        <div class="panel chat-window reveal">
          <div class="chat-top">
            <div class="contact"><div class="avatar">A</div><div><strong style="display:block;font-size:13px">Aarav</strong><span style="display:flex;align-items:center;gap:6px;color:var(--muted);font-size:10px"><i class="online"></i> online</span></div></div>
            <span style="color:var(--muted);font-size:11px">Private chat</span>
          </div>
          <div class="chat-body">
            <div class="bubble them">Hey! Did you see the new Bubblegum build?</div>
            <div class="bubble me">Yep. The interface feels much cleaner now.</div>
            <div class="bubble them">Exactly. Simple, fast, and still has personality.</div>
            <div class="bubble me">That is the goal. 👀</div>
          </div>
          <div class="chat-input"><div class="fake-input">Write a message…</div><button class="icon-btn" type="button" aria-label="Send demo message">↑</button></div>
        </div>

        <div class="value-grid" id="features">
          <article class="panel value-card reveal"><div class="value-icon">↯</div><div><h3>Real-time</h3><p>Messages are designed to feel immediate, with live presence and a focused conversation flow.</p></div></article>
          <article class="panel value-card reveal"><div class="value-icon">⌁</div><div><h3>Private</h3><p>Authentication, sessions and conversation membership are built around controlled access.</p></div></article>
          <article class="panel value-card reveal"><div class="value-icon">◌</div><div><h3>Media ready</h3><p>Share images and files inside conversations without turning the interface into a cluttered dashboard.</p></div></article>
          <article class="panel value-card reveal"><div class="value-icon">✦</div><div><h3>Distinctive</h3><p>Subtle Bubblegum pink, glass surfaces and motion give the product identity without overwhelming the user.</p></div></article>
        </div>
      </div>
      <div class="trust reveal">
        <div class="trust-item"><strong>Focused interface</strong>Clear hierarchy makes the next action obvious.</div>
        <div class="trust-item"><strong>Responsive by design</strong>Built to remain comfortable from desktop to mobile.</div>
        <div class="trust-item"><strong>Light or dark</strong>Choose the environment that feels right for you.</div>
      </div>
    </div>
  </section>

  <section class="section" id="about">
    <div class="container">
      <div class="section-head reveal">
        <div class="kicker">Why Bubblegum</div>
        <h2>Personality without the noise.</h2>
        <p>Most chat products are either extremely plain or overloaded with decoration. Bubblegum sits between the two: familiar enough to use instantly, distinctive enough to remember.</p>
      </div>
    </div>
  </section>

  <section class="cta">
    <div class="container">
      <div class="cta-card reveal">
        <div class="kicker">Start a conversation</div>
        <h2>Ready when you are.</h2>
        <p>Create your account, find your people and get straight to the conversation.</p>
        <a class="btn primary large magnetic" href="<?= htmlspecialchars($primaryUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($primaryText, ENT_QUOTES, 'UTF-8') ?> <span>↗</span></a>
      </div>
    </div>
  </section>
</main>

<footer>
  <div class="container footer-inner">
    <span>© <?= date('Y') ?> Bubblegum. Built for conversations.</span>
    <div class="footer-links"><a href="#home">Home</a><a href="#features">Features</a><a href="#about">About</a></div>
  </div>
</footer>

<script>
(() => {
  'use strict';

  const root = document.documentElement;
  const themeToggle = document.getElementById('themeToggle');
  const themeIcon = document.getElementById('themeIcon');
  const navInner = document.getElementById('navInner');
  const progress = document.getElementById('progress');
  const hero = document.querySelector('.hero');
  const heroCopy = document.getElementById('heroCopy');
  const camera = document.getElementById('camera');
  const pointer = document.getElementById('objectPointer');
  const maskWrap = document.getElementById('maskWrap');
  const reflection = document.getElementById('reflection');
  const reflectionLine = document.getElementById('reflectionLine');
  const heroBg = document.getElementById('heroBg');
  const heroGrid = document.getElementById('heroGrid');
  const scrollCue = document.getElementById('scrollCue');
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function setTheme(theme) {
    root.dataset.theme = theme;
    localStorage.setItem('bubblegum-theme', theme);
    const dark = theme === 'dark';
    themeIcon.innerHTML = dark
      ? '<path d="M21 12.7A8.5 8.5 0 1 1 11.3 3 6.8 6.8 0 0 0 21 12.7Z"/>'
      : '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>';
    themeToggle.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
  }

  const savedTheme = localStorage.getItem('bubblegum-theme');
  setTheme(savedTheme === 'light' ? 'light' : 'dark');
  themeToggle.addEventListener('click', () => setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark'));

  let targetY = window.scrollY;
  let smoothY = targetY;
  let ticking = false;
  let px = 0, py = 0;
  let pointerX = 0, pointerY = 0;

  function clamp(n, min, max) { return Math.max(min, Math.min(max, n)); }
  function easeInOut(t) { return t < .5 ? 2*t*t : 1 - Math.pow(-2*t + 2, 2) / 2; }
  function render() {
    ticking = false;
    targetY = window.scrollY;
    smoothY += (targetY - smoothY) * (reduceMotion ? 1 : .085);

    const rect = hero.getBoundingClientRect();
    const total = Math.max(1, hero.offsetHeight - window.innerHeight);
    const p = clamp(-rect.top / total, 0, 1);
    const cinematic = easeInOut(clamp(p / .86, 0, 1));

    progress.style.width = ((window.scrollY / Math.max(1, document.documentElement.scrollHeight - window.innerHeight)) * 100).toFixed(2) + '%';
    navInner.classList.toggle('scrolled', window.scrollY > 40);

    if (!reduceMotion) {
      const scale = 1 + cinematic * 2.15;
      const y = cinematic * 12;
      camera.style.transform = `translate3d(0,${y}px,0) scale(${scale})`;
      heroBg.style.transform = `translate3d(0,${cinematic * 28}px,0) scale(${1 + cinematic * .05})`;
      heroGrid.style.transform = `translate3d(0,${cinematic * 45}px,0) scale(${1 + cinematic * .08})`;
      heroCopy.style.opacity = String(1 - clamp(p / .30, 0, 1));
      heroCopy.style.transform = `translate(-50%,calc(-50% - ${cinematic * 90}px)) scale(${1 - cinematic * .08})`;
      reflection.style.transform = `translateX(-50%) scale(${1 + cinematic * 1.8})`;
      reflectionLine.style.transform = `translateX(-50%) scaleX(${1 + cinematic * 1.5})`;
      reflection.style.opacity = String(.2 * (1 - cinematic * .4));
      scrollCue.style.opacity = String(1 - clamp(p / .12, 0, 1));
    }

    if (Math.abs(targetY - smoothY) > .5) requestAnimationFrame(render);
  }

  function requestRender() {
    if (!ticking) { ticking = true; requestAnimationFrame(render); }
  }

  window.addEventListener('scroll', requestRender, { passive: true });
  window.addEventListener('resize', requestRender, { passive: true });
  requestRender();

  if (!reduceMotion) {
    window.addEventListener('pointermove', (event) => {
      const nx = (event.clientX / window.innerWidth - .5) * 2;
      const ny = (event.clientY / window.innerHeight - .5) * 2;
      pointerX += (nx - pointerX) * .07;
      pointerY += (ny - pointerY) * .07;
      pointer.style.transform = `rotateX(${-pointerY * 4}deg) rotateY(${pointerX * 5}deg)`;
    }, { passive: true });
  }

  document.querySelectorAll('.magnetic').forEach((button) => {
    if (reduceMotion) return;
    button.addEventListener('pointermove', (event) => {
      const r = button.getBoundingClientRect();
      const x = (event.clientX - r.left - r.width / 2) / r.width;
      const y = (event.clientY - r.top - r.height / 2) / r.height;
      button.style.setProperty('--mx', `${x * 5}px`);
      button.style.setProperty('--my', `${y * 4}px`);
    });
    button.addEventListener('pointerleave', () => {
      button.style.setProperty('--mx', '0px');
      button.style.setProperty('--my', '0px');
    });
  });

  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (entry.isIntersecting) {
        entry.target.classList.add('visible');
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: .12 });
  document.querySelectorAll('.reveal').forEach(el => observer.observe(el));
})();
</script>
</body>
</html>
