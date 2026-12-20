// Comportamentos simples, sem dependências (a política de segurança bloqueia scripts e estilos embutidos).
document.querySelectorAll('[data-pct]').forEach(function (el) {
  el.style.width = Math.max(0, Math.min(100, Number(el.dataset.pct))) + '%';
});
document.querySelectorAll('[data-alt]').forEach(function (el) {
  el.style.height = Math.max(1, Math.min(100, Number(el.dataset.alt))) + '%';
});
document.querySelectorAll('[data-confirmar]').forEach(function (el) {
  el.addEventListener('click', function (ev) {
    if (!window.confirm(el.dataset.confirmar)) { ev.preventDefault(); }
  });
});
