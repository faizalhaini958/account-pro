import { Head, Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Building2, ArrowLeft } from 'lucide-react';
import { Container, Section } from '@/Components/landing/Layout';
import { ThemeToggle } from '@/Components/ThemeToggle';
import { LanguageSwitcher } from '@/Components/LanguageSwitcher';

export interface LegalSection {
    /** Translation key segment, e.g. "eligibility" → `${ns}.eligibility.title` */
    key: string;
    title: string;
    paragraphs?: string[];
    list?: string[];
    /** Paragraphs shown after the list */
    after?: string[];
}

interface LegalPageProps {
    /** Translation namespace, e.g. "refund" */
    ns: string;
    title: string;
    lastUpdated: string;
    intro?: string[];
    sections: LegalSection[];
}

export default function LegalPage({ ns, title, lastUpdated, intro = [], sections }: LegalPageProps) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t(`${ns}.title`, title)} />

            <div className="min-h-screen bg-background">
                <header className="sticky top-0 z-50 w-full border-b bg-background/95 backdrop-blur supports-[backdrop-filter]:bg-background/60">
                    <Container>
                        <div className="flex h-11 items-center justify-between">
                            <Link href="/" className="flex items-center gap-2">
                                <Building2 className="h-6 w-6 text-primary" />
                                <span className="text-xl font-semibold">Buku Kira</span>
                            </Link>
                            <div className="flex items-center gap-4">
                                <LanguageSwitcher />
                                <ThemeToggle />
                                <Link
                                    href={route('login')}
                                    className="text-sm font-medium text-muted-foreground hover:text-foreground transition-colors"
                                >
                                    {t('landing.loginSignup')}
                                </Link>
                            </div>
                        </div>
                    </Container>
                </header>

                <Section className="py-20">
                    <Container>
                        <div className="max-w-3xl mx-auto">
                            <Link
                                href="/"
                                className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground mb-6"
                            >
                                <ArrowLeft className="h-4 w-4" />
                                {t('common.back', 'Back to home')}
                            </Link>

                            <h1 className="text-4xl font-normal tracking-tight mb-4">{t(`${ns}.title`, title)}</h1>
                            <p className="text-muted-foreground mb-8">{t(`${ns}.lastUpdated`, lastUpdated)}</p>

                            <div className="prose prose-neutral dark:prose-invert max-w-none">
                                {intro.map((p, i) => (
                                    <p key={i} className="text-muted-foreground mb-6">
                                        {t(`${ns}.intro.${i}`, p)}
                                    </p>
                                ))}

                                {sections.map((s, n) => (
                                    <div key={s.key}>
                                        <h2 className="text-2xl font-normal tracking-tight mt-8 mb-4">
                                            {t(`${ns}.${s.key}.title`, `${n + 1}. ${s.title}`)}
                                        </h2>
                                        {s.paragraphs?.map((p, i) => (
                                            <p key={i} className="text-muted-foreground mb-4">
                                                {t(`${ns}.${s.key}.p${i}`, p)}
                                            </p>
                                        ))}
                                        {s.list && (
                                            <ul className="list-disc pl-6 space-y-2 text-muted-foreground mb-6">
                                                {s.list.map((item, i) => (
                                                    <li key={i}>{t(`${ns}.${s.key}.li${i}`, item)}</li>
                                                ))}
                                            </ul>
                                        )}
                                        {s.after?.map((p, i) => (
                                            <p key={i} className="text-muted-foreground mb-4">
                                                {t(`${ns}.${s.key}.after${i}`, p)}
                                            </p>
                                        ))}
                                    </div>
                                ))}
                            </div>
                        </div>
                    </Container>
                </Section>

                <footer className="border-t py-6">
                    <Container>
                        <div className="grid grid-cols-1 md:grid-cols-4 gap-8 mb-8">
                            <div className="col-span-1 md:col-span-2">
                                <div className="flex items-center gap-2 mb-4">
                                    <Building2 className="h-6 w-6 text-primary" />
                                    <span className="text-xl font-semibold">Buku Kira</span>
                                </div>
                                <p className="text-sm text-muted-foreground max-w-md">{t('landing.footer.tagline')}</p>
                            </div>
                            <div>
                                <h3 className="font-semibold mb-3">{t('landing.footer.company')}</h3>
                                <ul className="space-y-2 text-sm text-muted-foreground">
                                    <li>
                                        <Link href={route('about')} className="hover:text-foreground transition-colors">
                                            {t('landing.footer.about')}
                                        </Link>
                                    </li>
                                </ul>
                            </div>
                            <div>
                                <h3 className="font-semibold mb-3">{t('landing.footer.legal')}</h3>
                                <ul className="space-y-2 text-sm text-muted-foreground">
                                    {(
                                        [
                                            ['privacy', 'landing.footer.privacy'],
                                            ['terms', 'landing.footer.terms'],
                                            ['refund', 'landing.footer.refund'],
                                            ['shipping', 'landing.footer.shipping'],
                                        ] as const
                                    ).map(([name, label]) => (
                                        <li key={name}>
                                            <Link href={route(name)} className="hover:text-foreground transition-colors">
                                                {t(label)}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                        <div className="border-t pt-8 flex flex-col md:flex-row justify-between items-center gap-4">
                            <p className="text-sm text-muted-foreground">
                                {t('landing.footer.copyright', { year: new Date().getFullYear() })}
                            </p>
                            <div className="flex gap-4">
                                <ThemeToggle />
                            </div>
                        </div>
                    </Container>
                </footer>
            </div>
        </>
    );
}
