import Directory from './organization-directory';
import type { DirectoryProps } from './organization-directory';

export default function Worksites(props: DirectoryProps) {
    return <Directory {...props} section="worksites" />;
}
