{{-- The menu groups start closed. On each page the group that holds it is the open one, so the menu shows where the user
     is and stays short. The home page is in a group without a heading, so nothing could open it again: it is never closed. --}}
<script>
    (() => {
        if (window.Alpine?.store('sidebar')) {
            return;
        }

        const groups = [...document.querySelectorAll('.fi-main-sidebar .fi-sidebar-group.fi-collapsible')];
        const active = groups.find((group) => group.classList.contains('fi-active'));
        const closed = groups.filter((group) => group.dataset.groupLabel !== ''
            && (active ? group !== active : group.classList.contains('fi-collapsed')));

        localStorage.setItem('filament:sidebar:collapsed_groups', JSON.stringify(closed.map((group) => group.dataset.groupLabel)));
        groups.forEach((group) => {
            group.classList.toggle('fi-collapsed', closed.includes(group));
            group.querySelector('.fi-sidebar-group-items').style.display = closed.includes(group) ? 'none' : '';
        });
    })();
</script>
