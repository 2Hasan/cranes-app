{{-- The menu groups start closed. On each page the group that holds it is the open one, so the menu shows where the user
     is and stays short. --}}
<script>
    (() => {
        const active = document.querySelector('.fi-main-sidebar .fi-sidebar-group.fi-active.fi-collapsible');

        if (! active || window.Alpine?.store('sidebar')) {
            return;
        }

        const others = [...document.querySelectorAll('.fi-main-sidebar .fi-sidebar-group.fi-collapsible')].filter((group) => group !== active);
        localStorage.setItem('filament:sidebar:collapsed_groups', JSON.stringify(others.map((group) => group.dataset.groupLabel)));
        active.classList.remove('fi-collapsed');
        active.querySelector('.fi-sidebar-group-items').style.display = '';
        others.forEach((group) => {
            group.classList.add('fi-collapsed');
            group.querySelector('.fi-sidebar-group-items').style.display = 'none';
        });
    })();
</script>
