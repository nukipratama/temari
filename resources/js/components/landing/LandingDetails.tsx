import AppCards from '@/components/landing/AppCards';
import DataUse, { type DataUseCopy } from '@/components/landing/DataUse';
import MatchFinder from '@/components/landing/MatchFinder';
import FoldCard from '@/components/ui/FoldCard';

/** Everything between the two asks, in one late download. */
export default function LandingDetails({
    dataUse,
    trainingDisclaimer,
}: Readonly<DataUseCopy>) {
    return (
        <div className="flex flex-col gap-10">
            <MatchFinder />
            <AppCards />
            {(dataUse ?? trainingDisclaimer) && (
                <FoldCard
                    title="your data"
                    detail="what we store, and who reads it"
                    findable
                >
                    <DataUse
                        dataUse={dataUse}
                        trainingDisclaimer={trainingDisclaimer}
                    />
                </FoldCard>
            )}
        </div>
    );
}
