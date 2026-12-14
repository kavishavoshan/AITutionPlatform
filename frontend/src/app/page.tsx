import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { appConfig } from "@/config/app";
import { HomeActions } from "@/features/auth/components/home-actions";

export default function Home() {
  return (
    <main className="flex min-h-screen items-center justify-center bg-background p-6">
      <Card className="w-full max-w-lg">
        <CardHeader>
          <Badge variant="secondary" className="w-fit">
            Development
          </Badge>
          <CardTitle className="text-2xl">{appConfig.name}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <p className="text-muted-foreground">
            AI-powered Sinhala examination marking and student performance management.
          </p>
          <div className="rounded-lg border p-4 text-sm">Frontend foundation initialized.</div>
          <HomeActions />
        </CardContent>
      </Card>
    </main>
  );
}
