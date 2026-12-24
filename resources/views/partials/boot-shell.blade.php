{{-- The app's chrome in skeleton form, painted from the HTML alone so a cold
     launch hands the iOS launch image to something app-shaped instead of an
     empty ground. Hidden by app.css the moment React renders into #app. --}}
<div id="boot-shell" aria-hidden="true" class="pointer-events-none fixed inset-0 z-40 bg-background pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)]">
    <div class="mx-auto flex w-full items-center justify-between gap-3 px-4 pt-[max(1rem,env(safe-area-inset-top))] min-[900px]:max-w-column min-[900px]:px-6 min-[1280px]:max-w-column-wide">
        <span class="flex h-11 items-center gap-2">
            <span class="skeleton size-5.5 rounded-full"></span>
            <span class="skeleton hidden h-3 w-10.5 rounded-sm min-[350px]:inline"></span>
        </span>
        <span class="flex items-center">
            <span class="flex size-11 items-center justify-center">
                <span class="skeleton size-5 rounded-full"></span>
            </span>
            <span class="skeleton ml-1.5 size-8 rounded-full"></span>
        </span>
    </div>
    <div class="mx-auto mt-8 flex w-full flex-col gap-4 px-4 min-[900px]:max-w-column min-[900px]:px-6 min-[1280px]:max-w-column-wide">
        <span class="skeleton h-3 w-16 rounded-sm"></span>
        <span class="skeleton h-10 w-44 rounded-md"></span>
        <span class="skeleton h-24 w-full rounded-xl"></span>
        <span class="skeleton h-44 w-full rounded-xl"></span>
    </div>
    <div class="fixed inset-x-0 bottom-0 bg-background pr-[max(0.875rem,env(safe-area-inset-right))] pb-[env(safe-area-inset-bottom)] pl-[max(0.875rem,env(safe-area-inset-left))]">
        <div class="mx-auto flex h-15.5 justify-around pt-2 min-[900px]:max-w-column min-[1280px]:max-w-column-wide">
            @for ($tab = 0; $tab < 4; $tab++)
                <span class="skeleton h-7 w-13 rounded-full"></span>
            @endfor
        </div>
    </div>
</div>
