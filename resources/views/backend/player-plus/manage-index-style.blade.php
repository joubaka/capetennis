<style>
  [data-plus-management].pp-directory .pp-banner :is(h1, a[href]) {color:#fff !important}
  .pp-directory.container-xxl {max-width:1150px; color:#132e51; overflow-wrap:anywhere}
  .pp-directory .pp-banner {
    display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap;
    background:radial-gradient(circle at 81% 180%,transparent 34%,#ffffff14 34.2% 34.5%,transparent 34.7%),
      linear-gradient(115deg,#112846,#12468a 70%,#1360b7);
    color:white; padding:1rem clamp(1rem,3vw,2rem) 1.5rem; border-radius:18px 18px 0 0;
  }
  .pp-banner h1 {color:white; font-size:clamp(1.5rem,3vw,2rem); font-weight:750; margin:0 0 1rem}
  .pp-banner a {display:inline-flex; align-items:center; min-height:48px; color:#dcecff; font-weight:600}
  .pp-banner nav {display:flex; flex-wrap:wrap; gap:.6rem}
  .pp-banner nav a {color:white; padding:.4rem .9rem; background:#ffffff15; border:1px solid #ffffff60; border-radius:9px}
  .pp-banner a:hover {color:white; text-decoration:underline}
  .pp-count {display:flex; align-items:center; gap:.8rem; font-weight:650; font-size:1.05rem}
  .pp-count strong {color:#ffb459; font-size:2.8rem; line-height:1; letter-spacing:-.04em}
  .pp-search,.pp-list {background:#fff; border:1px solid #d9e4f1; box-shadow:0 6px 20px #0b345507}
  .pp-search {
    display:grid; grid-template-columns:minmax(0,1.55fr) minmax(0,1fr) auto; gap:1rem;
    align-items:end; padding:1.4rem clamp(1rem,3vw,2rem); border-radius:0 0 18px 18px;
  }
  .pp-search > div {min-width:0}
  .pp-search label {display:block; font-weight:650; margin-bottom:.35rem}
  .pp-directory .pp-search :is(input,select,button) {min-height:50px; border-radius:10px; font-size:1rem; color:#163152}
  .pp-search button {background:#ffad47; font-weight:700; padding:.6rem 2rem; border:0}
  .pp-search button:hover {background:#ff9829}
  .pp-directory :is(a,button,input,select):focus-visible {outline:3px solid #2681ef; outline-offset:2px}
  .pp-directory .pp-banner a:focus-visible {outline-color:#ffb459}
  .pp-directory #plus-feedback:not(:empty) {margin-top:.8rem; color:#234f86}
  .pp-directory #plus-heading {font-size:1.15rem; margin:1.5rem 0 .8rem; font-weight:700}
  .pp-list {list-style:none; padding:0; border-radius:16px}
  .pp-list li + li {border-top:1px solid #e3ebf5}
  .pp-list .pp-player {
    display:grid; grid-template-columns:auto 1fr auto auto; align-items:center; gap:1rem;
    padding:1rem clamp(.9rem,2.5vw,1.6rem); color:#152f50; border-radius:12px;
  }
  .pp-list .pp-player:hover {background:#f1f7ff; color:#0957ac}
  .pp-avatar {display:grid; place-items:center; width:3rem; height:3rem; border-radius:50%; background:#e2efff; color:#1556a4; font-weight:700}
  .pp-name strong {font-size:1.05rem}
  .pp-player small {display:block; color:#536782; margin-top:.2rem; font-size:.875rem}
  .pp-access {text-align:right}
  .pp-state {display:inline-flex; align-items:center; gap:.4rem; background:#eef2f7; color:#475970; padding:.22rem .75rem; font-size:.85rem; font-weight:650; border-radius:99px}
  .pp-state::before {content:''; width:.45rem; height:.45rem; background:currentColor; border-radius:50%}
  .pp-active {background:#d9f8eb; color:#046748}
  .pp-suspended {background:#ffebed; color:#ab2531}
  .pp-arrow {font-size:1.8rem; color:#2565b3}
  .pp-empty {text-align:center; padding:2rem 1rem}
  .pp-empty strong {display:block; margin-bottom:.5rem}
  @media (max-width:767px) {
    .pp-search {grid-template-columns:1fr; gap:.7rem}
    .pp-list .pp-player {grid-template-columns:auto minmax(0,1fr) auto; gap:.5rem .7rem}
    .pp-access {grid-column:2; text-align:left}
    .pp-arrow {grid-area:1/3/3}
    .pp-avatar {width:2.5rem; height:2.5rem}
    .pp-count strong {font-size:1.8rem}
    .pp-banner nav a {font-size:.9rem; padding:.4rem .6rem}
  }
</style>
