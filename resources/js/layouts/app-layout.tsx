import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { Alert } from '@/components/ui/alert';
import { SidebarInset, SidebarProvider } from '@/components/ui/sidebar';
import { type BreadcrumbItem } from '@/types';

interface AppLayoutProps {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}

export default function AppLayout({ children, breadcrumbs }: AppLayoutProps) {
    return (
        <SidebarProvider>
            <AppSidebar />
            <SidebarInset className="pb-[calc(5rem+env(safe-area-inset-bottom))]">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <Alert role="note" variant="warning" className="mx-4 mt-4 w-auto">
                    九星気学の吉方位と象意を基に壁紙を作成します。宝くじの当選や当選確率の向上を保証するものではありません。
                </Alert>
                {children}
            </SidebarInset>
        </SidebarProvider>
    );
}
