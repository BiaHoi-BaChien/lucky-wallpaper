import { LucideIcon } from 'lucide-react';

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon;
}

export interface SharedData {
    auth: { user: User };
    integrations: {
        notion: {
            configured: boolean;
        };
    };
    flash: {
        operationId?: string;
        status?: string;
    };
    [key: string]: unknown;
}

export interface User {
    id: number;
    username: string;
    name: string;
    avatar?: string;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
