// The table of contents lists the headings of every tab on the page. This keeps
// only those of the tabs being read. Without JavaScript, all of them stay.
document.addEventListener("DOMContentLoaded", function () {
  var links = document.querySelectorAll(".md-nav--secondary a.md-nav__link[href^='#']");

  function update() {
    links.forEach(function (link) {
      var heading = document.getElementById(decodeURIComponent(link.hash.slice(1)));
      var block = heading && heading.closest(".tabbed-block");
      link.closest("li").hidden = !!block && block.getClientRects().length === 0;
    });
  }

  document.querySelectorAll(".tabbed-set > input").forEach(function (input) {
    input.addEventListener("change", update);
  });
  // The theme opens the tab an address points to without a change event.
  window.addEventListener("hashchange", function () { setTimeout(update); });
  window.addEventListener("load", function () { setTimeout(update); });
  update();
});
