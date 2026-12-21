{{-- Sets the stored sidebar width on <html> before first paint; app.js reapplies it after wire:navigate. --}}
<script>
    window.applyStoredSidebarWidth = () => {
        try {
            const px = parseFloat(localStorage.getItem(@js(config('ui.sidebar_width_key'))));
            if (px > 0) document.documentElement.style.setProperty('--sidebar-width', px + 'px');
        } catch (e) {}
    };
    window.applyStoredSidebarWidth();
</script>
