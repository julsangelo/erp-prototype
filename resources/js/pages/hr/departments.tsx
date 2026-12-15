import Directory from './organization-directory';
import type { DirectoryProps } from './organization-directory';

export default function Departments(props: DirectoryProps) {
    return <Directory {...props} section="departments" />;
}
