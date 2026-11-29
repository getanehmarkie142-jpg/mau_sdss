document.addEventListener('DOMContentLoaded', () => {
  const removeUnwantedHomepageText = () => {
    const main = document.querySelector('main');
    if (!main) {
      return;
    }

    const textPatterns = [
      'Student Portal',
      'Welcome to Mekdela Amba University Placement System',
      'This portal helps students access academic information',
      'Campus Highlights',
      'Quick Access Areas',
      'Student Support',
      'Get the latest updates, placement alerts, and deadline reminders',
      'Follow clear instructions to navigate the platform and complete tasks'
    ];

    const nodesToRemove = Array.from(main.querySelectorAll('section, div, article, aside'))
      .filter((node) => {
        const text = (node.textContent || '').replace(/\s+/g, ' ').trim();
        return textPatterns.some((pattern) => text.includes(pattern));
      });

    nodesToRemove.forEach((node) => node.remove());
  };

  removeUnwantedHomepageText();

  const slider = document.querySelector('.hero-slider');
  const slides = Array.from(document.querySelectorAll('.hero-slider .slide'));
  const dots = Array.from(document.querySelectorAll('.slider-dot'));
  const prevButton = document.querySelector('.slider-button.prev');
  const nextButton = document.querySelector('.slider-button.next');
  const heroCopy = document.querySelector('.hero-copy');
  const slideIntervalMs = 4500;
  let currentIndex = 0;
  let autoSlideTimer = null;

  if (!slider || slides.length === 0 || dots.length === 0) {
    return;
  }

  const updateSlideState = (index) => {
    slides.forEach((slide, slideIndex) => {
      slide.classList.toggle('active', slideIndex === index);
    });
    dots.forEach((dot, dotIndex) => {
      dot.classList.toggle('active', dotIndex === index);
      dot.setAttribute('aria-pressed', dotIndex === index ? 'true' : 'false');
    });
  };

  const triggerHeroCopyAnimation = () => {
    if (!heroCopy) {
      return;
    }
    heroCopy.classList.remove('animate');
    requestAnimationFrame(() => {
      heroCopy.classList.add('animate');
    });
  };

  const showSlide = (index) => {
    currentIndex = ((index % slides.length) + slides.length) % slides.length;
    updateSlideState(currentIndex);
    triggerHeroCopyAnimation();
  };

  const goToNextSlide = () => showSlide(currentIndex + 1);
  const goToPrevSlide = () => showSlide(currentIndex - 1);

  const startAutoSlide = () => {
    if (autoSlideTimer) {
      return;
    }
    autoSlideTimer = setInterval(goToNextSlide, slideIntervalMs);
  };

  const stopAutoSlide = () => {
    if (autoSlideTimer) {
      clearInterval(autoSlideTimer);
      autoSlideTimer = null;
    }
  };

  const resetAutoSlide = () => {
    stopAutoSlide();
    startAutoSlide();
  };

  dots.forEach((dot, index) => {
    dot.addEventListener('click', () => {
      showSlide(index);
      resetAutoSlide();
    });
  });

  if (prevButton) {
    prevButton.addEventListener('click', () => {
      goToPrevSlide();
      resetAutoSlide();
    });
  }

  if (nextButton) {
    nextButton.addEventListener('click', () => {
      goToNextSlide();
      resetAutoSlide();
    });
  }

  slider.addEventListener('mouseenter', stopAutoSlide);
  slider.addEventListener('mouseleave', startAutoSlide);
  slider.addEventListener('focusin', stopAutoSlide);
  slider.addEventListener('focusout', startAutoSlide);

  slider.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowRight') {
      event.preventDefault();
      goToNextSlide();
      resetAutoSlide();
    }
    if (event.key === 'ArrowLeft') {
      event.preventDefault();
      goToPrevSlide();
      resetAutoSlide();
    }
  });

  showSlide(currentIndex);
  startAutoSlide();
});
