import { Moon, Sun } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { useEffect } from 'react';
import { useTheme } from 'next-themes';

export function ThemeToggle() {
    const { resolvedTheme, setTheme } = useTheme();

    useEffect(() => {
        // Keep preferences saved by the previous toggle when the provider has no preference yet.
        const previousTheme = localStorage.getItem('theme');
        if (localStorage.getItem('vite-ui-theme') === null && (previousTheme === 'light' || previousTheme === 'dark')) {
            setTheme(previousTheme);
        }
        localStorage.removeItem('theme');
    }, [setTheme]);

    const toggleTheme = () => {
        setTheme(resolvedTheme === 'dark' ? 'light' : 'dark');
    };

    return (
        <Button
            variant="ghost"
            size="icon"
            onClick={toggleTheme}
            className="relative h-9 w-9"
        >
            <Sun className="h-[1.2rem] w-[1.2rem] rotate-0 scale-100 transition-all dark:-rotate-90 dark:scale-0" />
            <Moon className="absolute h-[1.2rem] w-[1.2rem] rotate-90 scale-0 transition-all dark:rotate-0 dark:scale-100" />
            <span className="sr-only">Toggle theme</span>
        </Button>
    );
}
