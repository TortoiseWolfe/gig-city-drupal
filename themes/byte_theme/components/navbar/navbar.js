import { ComponentType, ComponentInstance } from "../../lib/component.js";
import { measureScrollbarAndObserve } from "../../lib/measureScrollbar.js";

class Navbar extends ComponentInstance {
  #savedAsOpen = false;

  // Bound Escape-to-close handler (#32). Stored as a field so remove() can
  // detach it on teardown — an anonymous listener could never be removed.
  // Only acts while the mobile menu is open; ignores Escape otherwise.
  #onKeydown = (e) => {
    if (e.key === "Escape" && this.isOpen) {
      this.isOpen = false;
    }
  };

  // Window/MQ/observer-level state, stored so remove() can detach it (#74 review).
  #scrollHandler;
  #scrollHandlerAttached = false;
  #detachScroll;
  #desktopMQ;
  #onMQChange;
  #intersectionObserver;

  init() {
    this.closeButton = this.el.querySelector(".navbar--hide-menu");
    this.menuButton = this.el.querySelector(".navbar--hamburger");
    this.menu = this.el.querySelector(".navbar--menu");

    measureScrollbarAndObserve(this.el.querySelector(".navbar--dropdown-menu"));

    this.menuButton.addEventListener("click", () => {
      this.menu.querySelectorAll(".dropdown-menu__expand-button--has-been-opened").forEach((button) => {
        button.classList.remove("dropdown-menu__expand-button--has-been-opened");
      });
      this.isOpen = true;
    });

    this.closeButton.addEventListener("click", () => {
      this.isOpen = false;
    });

    // Close menu when any link is clicked (especially anchor links like /#benefits)
    this.menu.addEventListener("click", (e) => {
      if (e.target.closest("a")) {
        this.isOpen = false;
      }
    });

    // Escape closes the open mobile menu (#32). Listen on document so the key
    // works regardless of where focus currently sits inside the menu.
    document.addEventListener("keydown", this.#onKeydown);

    // Keep up with scroll amount for mobile menu positioning.
    // Track attachment state so re-entering the mobile breakpoint or the
    // intersection-observer callback firing repeatedly doesn't stack
    // duplicate scroll listeners. addEventListener dedupes identical
    // (target, type, handler, capture) tuples but `removeEventListener`
    // still incurs a DOM scan, so the flag also avoids needless work.
    // Store the scroll handler + media query + observer as instance state so
    // remove() can detach them — these are window/MQ/observer-level (they
    // outlive this.el), unlike the element-scoped click listeners above which
    // are GC'd with the DOM node.
    this.#scrollHandler = this.measureScrollTop.bind(this);
    this.#desktopMQ = window.matchMedia("(min-width: 48rem)");
    const attachScroll = () => {
      if (this.#scrollHandlerAttached) return;
      window.addEventListener("scroll", this.#scrollHandler);
      this.#scrollHandlerAttached = true;
    };
    const detachScroll = () => {
      if (!this.#scrollHandlerAttached) return;
      window.removeEventListener("scroll", this.#scrollHandler);
      this.#scrollHandlerAttached = false;
    };
    this.#detachScroll = detachScroll;

    // Attach on page load only if less than desktop width AND navbar is visible.
    if (!this.#desktopMQ.matches && this.el.getBoundingClientRect().bottom > 0) {
      this.#scrollHandler();
      attachScroll();
    }

    // Respond to window width changes, also checking scroll position.
    this.#onMQChange = (e) => {
      if (!e.matches && this.el.getBoundingClientRect().bottom > 0) {
        this.#scrollHandler();
        attachScroll();
      } else {
        detachScroll();
      }
    };
    this.#desktopMQ.addEventListener("change", this.#onMQChange);

    // Respond to scroll position changes, also checking window width.
    this.#intersectionObserver = new IntersectionObserver((entries) => {
      for (const entry of entries) {
        if (entry.isIntersecting && !this.#desktopMQ.matches) {
          this.#scrollHandler();
          attachScroll();
        } else {
          detachScroll();
        }
      }
    });

    this.#intersectionObserver.observe(this.el);
  }

  // Teardown hook — ComponentType.removeComponent() calls this before dropping
  // the instance when its DOM is removed (#32). Detach everything bound at the
  // document / window / media-query / observer level so a removed navbar leaves
  // nothing firing against a detached element. (Element-scoped click listeners
  // are GC'd with this.el and need no explicit removal.)
  remove() {
    document.removeEventListener("keydown", this.#onKeydown);
    this.#detachScroll?.();
    this.#desktopMQ?.removeEventListener("change", this.#onMQChange);
    this.#intersectionObserver?.disconnect();
  }

  set isOpen(value) {
    // Remember whether the menu was open so we only restore focus on a real
    // open→close transition (not on the initial isOpen=false during init).
    const wasOpen = this.#savedAsOpen;
    if (value) {
      // Reset scroll offset so menu isn't pushed off-screen
      document.documentElement.style.setProperty("--navbar-scroll-top", "0px");
      this.menu.classList.add("navbar--menu--open");
      this.menu.querySelector("a, button").focus();
      document.documentElement.classList.add("navbar-modal-open");
    } else {
      this.menu.classList.remove("navbar--menu--open");
      document.documentElement.classList.remove("navbar-modal-open");
      // Restore actual scroll position
      this.measureScrollTop();
      // A11y (#32): return focus to the hamburger when closing an open menu,
      // so keyboard/SR users aren't stranded on a now-hidden menu item.
      if (wasOpen && this.menuButton) {
        this.menuButton.focus();
      }
    }

    // Keep the hamburger button's ARIA state in sync so screen readers
    // know whether the menu is currently open. Accessibility tests in
    // tests/e2e/accessibility.spec.ts enforce this.
    if (this.menuButton) {
      this.menuButton.setAttribute("aria-expanded", value ? "true" : "false");
    }

    this.#savedAsOpen = !!value;
  }

  get isOpen() {
    return this.#savedAsOpen;
  }

  measureScrollTop() {
    document.documentElement.style.setProperty("--navbar-scroll-top", `${window.scrollY}px`);
  }
}

window.navbar = new ComponentType(Navbar, "navbar", ".navbar");
