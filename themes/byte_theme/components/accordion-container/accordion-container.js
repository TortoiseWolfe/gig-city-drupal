import { ComponentType, ComponentInstance } from "../../lib/component.js";
import currentlyInCanvasEditor from "../../lib/currentlyInCanvasEditor.js";

class AccordionContainer extends ComponentInstance {
  // Bound so remove() can detach it (consistency with accordion/navbar
  // teardown — the listener is element-scoped so it's GC'd with this.el, but
  // the explicit remove() keeps the lifecycle uniform; #74 review).
  #onAccordionOpen = (e) => {
    // Close all descendant accordions except the one that just opened.
    const otherAccordionInstances = window.byte_themeComponents.accordion.instances.filter(
      (accordion) => this.el.contains(accordion.el) && e.target !== accordion.el,
    );
    otherAccordionInstances.forEach((instance) => {
      instance.isOpen = false;
    });
  };

  init() {
    if (currentlyInCanvasEditor()) {
      return;
    }

    // Listen for `accordionopen` events bubbling up from descendant accordions.
    this.el.addEventListener("accordionopen", this.#onAccordionOpen);
  }

  remove() {
    this.el?.removeEventListener("accordionopen", this.#onAccordionOpen);
  }
}

new ComponentType(AccordionContainer, "accordionContainer", ".accordion-container");
