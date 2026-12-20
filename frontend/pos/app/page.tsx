import { Access } from "@pos/access";
import { getApiBaseUrl } from "@/lib/api";

export default function Home() {
  return <Access mode="pos" api={getApiBaseUrl()} />;
}
