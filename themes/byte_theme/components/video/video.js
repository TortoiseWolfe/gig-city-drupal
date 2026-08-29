import { ComponentType, ComponentInstance } from "../../lib/component.js";
import currentlyInCanvasEditor from "../../lib/currentlyInCanvasEditor.js";

class Video extends ComponentInstance {
  #isPlaying = false;

  // Bound handlers so remove() can detach them (consistency with the other
  // components' teardown; these listeners are element-scoped so they're GC'd
  // with this.el, but the explicit remove() keeps the lifecycle uniform; #74).
  #onPlayPauseClick = () => { this.togglePlayPause(); };
  #onPlay = () => { this.#isPlaying = true; this.updateIcon(); };
  #onPause = () => { this.#isPlaying = false; this.updateIcon(); };
  #onEnded = () => { this.#isPlaying = false; this.updateIcon(); };

  init() {
    if (currentlyInCanvasEditor()) {
      // In Canvas editor, don't initialize video controls
      return;
    }

    // Get references to the video element and controls
    this.videoElement = this.el.querySelector("video");
    this.playPauseButton = this.el.querySelector(".video-controls button");

    // If no controls are present, exit early
    if (!this.playPauseButton || !this.videoElement) {
      return;
    }

    // Get the icon elements for toggling
    this.playIcon = this.playPauseButton.querySelector(".video-icon-play");
    this.pauseIcon = this.playPauseButton.querySelector(".video-icon-pause");

    // Set initial state based on video autoplay attribute
    this.#isPlaying = this.videoElement.autoplay;

    // Update icon to match initial state
    this.updateIcon();

    // Add click listener to play/pause button
    this.playPauseButton.addEventListener("click", this.#onPlayPauseClick);

    // Listen to video events to keep state in sync
    this.videoElement.addEventListener("play", this.#onPlay);
    this.videoElement.addEventListener("pause", this.#onPause);
    this.videoElement.addEventListener("ended", this.#onEnded);
  }

  remove() {
    this.playPauseButton?.removeEventListener("click", this.#onPlayPauseClick);
    this.videoElement?.removeEventListener("play", this.#onPlay);
    this.videoElement?.removeEventListener("pause", this.#onPause);
    this.videoElement?.removeEventListener("ended", this.#onEnded);
  }

  togglePlayPause() {
    if (this.#isPlaying) {
      this.videoElement.pause();
    } else {
      this.videoElement.play();
    }
  }

  updateIcon() {
    // Toggle icon visibility based on playing state
    if (this.#isPlaying) {
      this.playIcon.classList.add("hidden");
      this.pauseIcon.classList.remove("hidden");
    } else {
      this.playIcon.classList.remove("hidden");
      this.pauseIcon.classList.add("hidden");
    }

    // Update aria-label for accessibility
    const label = this.#isPlaying ? "Pause video" : "Play video";
    this.playPauseButton.setAttribute("aria-label", label);
  }

  get isPlaying() {
    return this.#isPlaying;
  }
}

new ComponentType(Video, "video", ".video-component");
