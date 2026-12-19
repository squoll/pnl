let deferredPrompt;

// Register Service Worker
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    // Try to register the service worker from the root
    navigator.serviceWorker.register('/sw.js').catch(err => {
      console.log('ServiceWorker registration failed: ', err);
    });
  });
}

// Create the install banner
const installBanner = document.createElement('div');
installBanner.className = 'pwa-install-banner';
installBanner.style.cssText = `
  position: fixed;
  bottom: 0;
  left: 0;
  right: 0;
  background-color: #252636;
  color: white;
  padding: 12px 16px;
  border-top: 1px solid #374151;
  display: none;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  z-index: 1035;
  box-shadow: 0 -4px 16px rgba(0,0,0,0.35);
`;

const textDiv = document.createElement('div');
textDiv.style.fontSize = '0.9rem';
textDiv.innerText = 'Добавьте приложение на главный экран для быстрого доступа.';
installBanner.appendChild(textDiv);

const btnDiv = document.createElement('div');
btnDiv.style.cssText = 'display: flex; align-items: center; gap: 8px; flex-shrink: 0;';
const installBtn = document.createElement('button');
installBtn.innerText = 'Установить';
installBtn.className = 'btn btn-primary btn-sm';
installBtn.style.minHeight = '44px';
btnDiv.appendChild(installBtn);

const closeBtn = document.createElement('button');
closeBtn.innerText = '✕';
closeBtn.setAttribute('aria-label', 'Close');
closeBtn.className = 'btn btn-sm btn-outline-light';
closeBtn.style.cssText = 'min-width: 44px; min-height: 44px;';
btnDiv.appendChild(closeBtn);

installBanner.appendChild(btnDiv);
document.body.appendChild(installBanner);

// Handle PWA installation
window.addEventListener('beforeinstallprompt', (e) => {
  // Prevent Chrome from showing the mini-infobar
  e.preventDefault();
  // Stash the event so it can be triggered later.
  deferredPrompt = e;
  // Update UI to notify the user they can install the PWA
  installBanner.style.display = 'flex';
});

installBtn.addEventListener('click', async () => {
  if (deferredPrompt) {
    installBanner.style.display = 'none';
    deferredPrompt.prompt();
    const { outcome } = await deferredPrompt.userChoice;
    deferredPrompt = null;
  }
});

closeBtn.addEventListener('click', () => {
  installBanner.style.display = 'none';
});

// iOS standalone detection
const isIos = () => {
  const userAgent = window.navigator.userAgent.toLowerCase();
  return /iphone|ipad|ipod/.test(userAgent);
}
const isInStandaloneMode = () => ('standalone' in window.navigator) && (window.navigator.standalone);

if (isIos() && !isInStandaloneMode()) {
  // Show a manual prompt for iOS
  textDiv.innerText = 'Установите приложение: нажмите "Поделиться" и выберите "На экран «Домой»"';
  installBtn.style.display = 'none';
  installBanner.style.display = 'flex';
}
